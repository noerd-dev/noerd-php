<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Noerd\CustomPages\CustomPage;
use Noerd\Dashboard\Dashboard;
use Noerd\Resources\Action;
use Noerd\Resources\Dialog;
use Noerd\Resources\Lookup;
use Noerd\Resources\Resource;
use Noerd\Resources\Step;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Every resource, action, dialog, lookup, custom page and dashboard class of the installation, cached by `noerd:cache`.
 *
 * @internal
 */
final class ResourceDirectory
{
    public const PROJECT_NAMESPACE = 'App\\Resources';

    /** The folders next to `Resources` whose classes are found, each with what its classes extend. */
    private const SIBLINGS = [
        'Actions' => Action::class,
        'Dialogs' => Dialog::class,
        'Lookups' => Lookup::class,
        'CustomPages' => CustomPage::class,
        'Dashboards' => Dashboard::class,
    ];

    /** @var array<string, true> */
    private static array $misnamed = [];

    /** @var list<string> the namespaces of resource classes */
    private array $namespaces = [];

    /** @var array<string, ResourceDefinition>|null */
    private ?array $definitions = null;

    /** @var array<string, string>|null plural => key */
    private ?array $byPlural = null;

    /** @var array<string, list<string>>|null model class => keys */
    private ?array $byModel = null;

    /** @var array<string, array<string, array<string, mixed>>>|null resource class => action name => spec */
    private ?array $actionClasses = null;

    /** @var array<string, array<string, class-string<Lookup>>>|null */
    private ?array $lookupClasses = null;

    /** @var array<string, class-string<Dialog>>|null */
    private ?array $standaloneDialogs = null;

    /** @var array<string, mixed>|null the cache file, empty while there is none for these namespaces */
    private ?array $cached = null;

    /** @var array<string, list<class-string>> `{folder}:{parent}` => classes */
    private array $siblings = [];

    /**
     * `{namespace}\{StudlyKey}Resource`.
     */
    public static function conventionClass(string $namespace, string $key): string
    {
        $class = Str::studly($key) . 'Resource';
        $namespace = mb_trim($namespace, '\\');

        return $namespace === '' ? $class : $namespace . '\\' . $class;
    }

    /**
     * @param  array{key: string, file: string, resource: class-string<Resource>, data: array<string, mixed>}  $contract
     *
     * @throws InvalidResourceDefinitionException for a contract that cannot be read
     */
    public static function definitionOf(array $contract): ResourceDefinition
    {
        return ResourceDefinitionLoader::fromArray($contract['key'], $contract['data'], $contract['file'], $contract['resource'], fromScreens: true);
    }

    public function addNamespace(string $namespace): void
    {
        $namespace = mb_trim($namespace, '\\');

        if (in_array($namespace, $this->namespaces, true)) {
            return;
        }

        $this->namespaces[] = $namespace;
        $this->forget();
    }

    /**
     * The project's namespace comes last.
     *
     * @return list<string>
     */
    public function namespaces(): array
    {
        return array_values(array_unique([...$this->namespaces, self::PROJECT_NAMESPACE]));
    }

    /**
     * @return array<string, array{key: string, file: string, resource: class-string<Resource>, data: array<string, mixed>}>
     */
    public function contracts(): array
    {
        $contracts = [];

        foreach ($this->resourceFiles() as ['key' => $key, 'file' => $file, 'class' => $class]) {
            $data = ScreenContract::of($key, app($class));

            if ($data === null) {
                continue;
            }

            if (isset($contracts[$key])) {
                throw new InvalidArgumentException(sprintf(
                    'The resource [%s] is declared twice: %s and %s. A key names one resource of the installation.',
                    $key,
                    $contracts[$key]['resource'],
                    $class,
                ));
            }

            $contracts[$key] = ['key' => $key, 'file' => $file, 'resource' => $class, 'data' => $data];
        }

        ksort($contracts);

        return $contracts;
    }

    /**
     * The subclasses of `$parent` in the folder next to each resource namespace (`Actions` next to `Resources`) and below it.
     *
     * @template T of object
     *
     * @param  class-string<T>  $parent
     * @return list<class-string<T>>
     */
    public function siblingClasses(string $folder, string $parent): array
    {
        return $this->siblings["{$folder}:{$parent}"] ??= $this->cached()['classes'][$folder][$parent] ?? $this->findSiblings($folder, $parent);
    }

    /**
     * What stands in the folders of the steps, lookups, custom pages and dashboards without being one, with the reason.
     *
     * @return array<string, string> file => reason
     */
    public function strangers(): array
    {
        $strangers = [];

        foreach (self::SIBLINGS as $folder => $parent) {
            foreach ($this->siblingNamespaces($folder) as $namespace) {
                foreach (self::classesBelow($namespace) as $class => $file) {
                    $isClass = self::loads($class);

                    if (interface_exists($class, false) || trait_exists($class, false) || enum_exists($class, false)) {
                        continue;
                    }

                    if (! $isClass) {
                        $strangers[$file] = sprintf('The file holds no class %s: name the class after the file and its namespace after the folder.', $class);
                    } elseif (! is_subclass_of($class, $parent) && ! is_subclass_of($class, Step::class) && ! (new ReflectionClass($class))->isAbstract()) {
                        $strangers[$file] = sprintf('%s stands in %s but does not extend %s, so nothing finds it.', class_basename($class), $folder, $parent);
                    }
                }
            }
        }

        return $strangers;
    }

    /**
     * @return array<string, ResourceDefinition>
     */
    public function all(): array
    {
        return $this->definitions ??= $this->load();
    }

    public function has(string $key): bool
    {
        return isset($this->all()[$key]);
    }

    public function get(string $key): ?ResourceDefinition
    {
        return $this->all()[$key] ?? null;
    }

    public function keyOfPlural(string $plural): ?string
    {
        if ($this->byPlural === null) {
            $this->byPlural = [];
            foreach ($this->all() as $key => $definition) {
                $this->byPlural[$definition->plural] = $key;
            }
        }

        return $this->byPlural[$plural] ?? null;
    }

    /**
     * @return list<string>
     */
    public function keysOfModel(string $modelClass): array
    {
        if ($this->byModel === null) {
            $this->byModel = [];
            foreach ($this->all() as $key => $definition) {
                $this->byModel[mb_ltrim($definition->model, '\\')][] = $key;
            }
        }

        return $this->byModel[mb_ltrim($modelClass, '\\')] ?? [];
    }

    public function cache(): string
    {
        $this->forget();

        $path = self::cachePath();
        $classes = [];

        foreach (self::SIBLINGS as $folder => $parent) {
            $classes[$folder][$parent] = $this->findSiblings($folder, $parent);
        }

        file_put_contents($path, '<?php return ' . var_export([
            'namespaces' => $this->namespaces(),
            'contracts' => $this->contracts(),
            'classes' => $classes,
            'actions' => $this->actionClasses(),
            'dialogs' => $this->standaloneDialogs(),
            'lookups' => $this->lookupClasses(),
        ], true) . ';' . PHP_EOL);
        $this->forget();

        return $path;
    }

    public function clearCache(): void
    {
        if (is_file($path = self::cachePath())) {
            unlink($path);
        }

        $this->forget();
    }

    public function forget(): void
    {
        TableFields::forget();
        ScreenFields::forget();
        $this->definitions = null;
        $this->byPlural = null;
        $this->byModel = null;
        $this->actionClasses = null;
        $this->lookupClasses = null;
        $this->standaloneDialogs = null;
        $this->cached = null;
        $this->siblings = [];
    }

    /**
     * A name two classes share stops the boot.
     *
     * @param  class-string<Resource>  $resource
     * @return array<string, array<string, mixed>>
     */
    public function actionsOf(string $resource): array
    {
        return $this->actionClasses()[mb_ltrim($resource, '\\')] ?? [];
    }

    /**
     * The dialogs without a resource, by their name.
     *
     * @return array<string, class-string<Dialog>>
     */
    public function standaloneDialogs(): array
    {
        $this->actionClasses();

        return $this->standaloneDialogs ?? [];
    }

    /**
     * @return class-string<Dialog>|null
     */
    public function standaloneDialog(string $name): ?string
    {
        return $this->standaloneDialogs()[$name] ?? null;
    }

    /**
     * A name two classes share stops the boot: it is the name of the MCP tool.
     *
     * @param  class-string<Resource>  $resource
     * @return array<string, class-string<Lookup>>
     */
    public function lookupsOf(string $resource): array
    {
        return $this->lookupClasses()[mb_ltrim($resource, '\\')] ?? [];
    }

    /**
     * The key of the resource a lookup belongs to.
     */
    public function keyOfLookup(string $name): ?string
    {
        foreach ($this->lookupClasses() as $resource => $lookups) {
            if (isset($lookups[$name])) {
                return $this->keysOfResource($resource)[0] ?? null;
            }
        }

        return null;
    }

    /**
     * @param  class-string<Resource>  $resource
     * @return list<string>
     */
    public function keysOfResource(string $resource): array
    {
        return array_keys(array_filter($this->all(), fn(ResourceDefinition $definition): bool => $definition->resource === $resource));
    }

    /**
     * The folder next to `Resources` of every package that ships resources (`Services`, `Actions`, …).
     *
     * @return list<string>
     */
    public function siblingDirectories(string $folder): array
    {
        $directories = [];

        foreach ($this->siblingNamespaces($folder) as $namespace) {
            $directory = self::directoryOf($namespace);

            if ($directory !== null) {
                $directories[] = $directory;
            }
        }

        return array_values(array_unique($directories));
    }

    private static function cachePath(): string
    {
        return app()->bootstrapPath('cache/noerd-resources.php');
    }

    /**
     * The class each PHP file of a namespace and the folders below it should hold.
     *
     * @return array<string, string> class => file
     */
    private static function classesBelow(string $namespace, string $suffix = ''): array
    {
        $directory = self::directoryOf($namespace);
        $classes = [];

        if ($directory === null) {
            return [];
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), $suffix . '.php')) {
                $relative = mb_substr($file->getPathname(), mb_strlen($directory) + 1, -4);
                $classes[$namespace . '\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative)] = $file->getPathname();
            }
        }

        ksort($classes);

        return $classes;
    }

    /**
     * Whether the file of the class holds it; a file that does not is loaded once, or PHP stops at its second load.
     */
    private static function loads(string $class): bool
    {
        if (isset(self::$misnamed[$class])) {
            return false;
        }

        if (class_exists($class)) {
            return true;
        }

        self::$misnamed[$class] = true;

        return false;
    }

    private static function directoryOf(string $namespace): ?string
    {
        $namespace = mb_trim($namespace, '\\') . '\\';
        $found = null;
        $length = 0;

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            foreach ($loader->getPrefixesPsr4() as $prefix => $paths) {
                if (! str_starts_with($namespace, $prefix) || mb_strlen($prefix) <= $length) {
                    continue;
                }

                foreach ($paths as $path) {
                    $directory = $path . '/' . str_replace('\\', '/', mb_rtrim(mb_substr($namespace, mb_strlen($prefix)), '\\'));

                    if (is_dir($directory)) {
                        $found = realpath($directory) ?: $directory;
                        $length = mb_strlen($prefix);
                    }
                }
            }
        }

        return $found;
    }

    /**
     * A dialog without a resource runs on no record, on no ticked rows and under no permission of a model.
     *
     * @param  class-string<Dialog>  $class
     * @param  array<string, mixed>  $spec
     * @return class-string<Dialog>
     */
    private static function standalone(string $class, array $spec): string
    {
        foreach (['record' => 'the record of handle()', 'bulk' => '$bulk'] as $key => $part) {
            if (($spec[$key] ?? false) === true) {
                throw new InvalidArgumentException(sprintf('The dialog %s names no $resource, so it runs on no record: drop %s or name its $resource.', $class, $part));
            }
        }

        if (($spec['permission'] ?? 'update') !== 'update') {
            throw new InvalidArgumentException(sprintf('The dialog %s names no $resource, so no permission of a model guards it: drop $permission and name a $requires, or name its $resource.', $class));
        }

        return $class;
    }

    /**
     * The record `handle()` takes is the model of the resource.
     *
     * @param  class-string<Step|Lookup>  $class
     */
    private static function assertRecord(string $class, Step|Lookup $step): void
    {
        $record = $step->handler()->record;

        if ($record === null || ($step instanceof Step && ! $step->hasResource())) {
            return;
        }

        $model = $step->resource()::model();

        if (! is_a($model, $record, true)) {
            throw new InvalidArgumentException(sprintf('%s::handle() takes a %s, but %s holds %s.', $class, $record, $step->resource(), $model));
        }
    }

    /**
     * @return array<string, array<string, class-string<Lookup>>>
     */
    private function lookupClasses(): array
    {
        if ($this->lookupClasses !== null) {
            return $this->lookupClasses;
        }

        if (isset($this->cached()['lookups'])) {
            return $this->lookupClasses = $this->cached()['lookups'];
        }

        $actions = $this->standaloneDialogs();
        foreach ($this->actionClasses() as $byName) {
            foreach ($byName as $name => $spec) {
                $actions[$name] = $spec['class'];
            }
        }

        $byResource = [];
        $names = [];

        foreach ($this->siblingClasses('Lookups', Lookup::class) as $class) {
            $name = $class::name();
            $other = $names[$name] ?? $actions[$name] ?? null;

            if ($other !== null) {
                throw new InvalidArgumentException(sprintf('The lookup [%s] is declared twice: %s and %s. A name names one action or lookup of the installation.', $name, $other, $class));
            }

            $names[$name] = $class;
            $lookup = app($class);
            self::assertRecord($class, $lookup);
            $byResource[mb_ltrim($lookup->resource(), '\\')][$name] = $class;
        }

        return $this->lookupClasses = $byResource;
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function actionClasses(): array
    {
        if ($this->actionClasses !== null) {
            return $this->actionClasses;
        }

        if (isset($this->cached()['actions'])) {
            $this->standaloneDialogs = $this->cached()['dialogs'];

            return $this->actionClasses = $this->cached()['actions'];
        }

        $byResource = [];
        $standalone = [];
        $names = [];

        foreach ([...$this->siblingClasses('Actions', Action::class), ...$this->siblingClasses('Dialogs', Dialog::class)] as $class) {
            $name = $class::name();

            if (isset($names[$name])) {
                throw new InvalidArgumentException(sprintf('The step [%s] is declared twice: %s and %s. A name names one action or dialog of the installation.', $name, $names[$name], $class));
            }

            $names[$name] = $class;
            $action = app($class);
            $spec = $action->spec();
            self::assertRecord($class, $action);

            if ($action instanceof Dialog && $action->standsAlone()) {
                $standalone[$name] = self::standalone($class, $spec);

                continue;
            }

            $byResource[mb_ltrim($action->resource(), '\\')][$name] = $spec;
        }

        $this->standaloneDialogs = $standalone;

        return $this->actionClasses = $byResource;
    }

    /**
     * @return list<array{key: string, file: string, class: class-string<Resource>}>
     */
    private function resourceFiles(): array
    {
        $files = [];

        foreach ($this->namespaces() as $namespace) {
            foreach (self::classesBelow($namespace, 'Resource') as $class => $file) {
                if (self::loads($class) && is_subclass_of($class, Resource::class) && ! (new ReflectionClass($class))->isAbstract()) {
                    $files[$class] = ['key' => Str::snake(Str::beforeLast(class_basename($class), 'Resource')), 'file' => $file, 'class' => $class];
                }
            }
        }

        return array_values($files);
    }

    /**
     * @return array<string, ResourceDefinition>
     */
    private function load(): array
    {
        return array_map(self::definitionOf(...), $this->cached()['contracts'] ?? $this->contracts());
    }

    /**
     * The cache file, unless it was written for other packages than the installed ones.
     *
     * @return array<string, mixed>
     */
    private function cached(): array
    {
        if ($this->cached !== null) {
            return $this->cached;
        }

        $cache = is_file(self::cachePath()) ? require self::cachePath() : [];

        return $this->cached = ($cache['namespaces'] ?? null) === $this->namespaces() ? $cache : [];
    }

    /**
     * @return list<string>
     */
    private function siblingNamespaces(string $folder): array
    {
        return array_values(array_unique(array_map(
            fn(string $namespace): string => Str::beforeLast(mb_trim($namespace, '\\'), '\\') . '\\' . $folder,
            $this->namespaces(),
        )));
    }

    /**
     * @param  class-string  $parent
     * @return list<class-string>
     */
    private function findSiblings(string $folder, string $parent): array
    {
        $classes = [];

        foreach ($this->siblingNamespaces($folder) as $namespace) {
            foreach (array_keys(self::classesBelow($namespace)) as $class) {
                if (self::loads($class) && is_subclass_of($class, $parent) && ! (new ReflectionClass($class))->isAbstract()) {
                    $classes[] = $class;
                }
            }
        }

        return array_values(array_unique($classes));
    }
}
