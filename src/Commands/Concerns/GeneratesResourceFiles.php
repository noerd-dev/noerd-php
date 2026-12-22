<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Closure;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

use function Laravel\Prompts\select;

use Noerd\CustomPages\Attributes\Tool;
use Noerd\CustomPages\CustomPage;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\HostFrontend;
use Noerd\Helpers\ListColumnIntrospection;
use Noerd\Helpers\ModulesPath;
use Noerd\Helpers\NavigationFile;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\SecretNames;
use Noerd\Helpers\StubPaths;
use Noerd\Models\NoerdApp;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ModelResource;
use Noerd\Services\RelationFieldRegistryService;
use ParseError;
use PhpToken;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

trait GeneratesResourceFiles
{
    protected const EXCLUDED_COLUMNS = [
        'id',
        'tenant_id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    /**
     * DB column types the list shows as text but the form edits differently.
     */
    protected const TYPE_MAP_DETAIL = [
        'text' => 'textarea',
        'longtext' => 'textarea',
        'mediumtext' => 'textarea',
    ];

    /**
     * DB column types the generated YAML leaves out: a JSON document needs a hand-written field.
     */
    protected const SKIPPED_TYPES = ['json', 'jsonb'];

    protected const LIST_TO_DETAIL_TYPE = [
        'bool' => 'checkbox',
        'number' => 'number',
        'date' => 'date',
        'datetime' => 'datetime',
        'time' => 'time',
    ];

    protected const MAX_LIST_COLUMNS = 8;

    protected const CHANNEL_LINES = ['channels:', '  - screen', '  #- api', '  - mcp', '  #- agent'];

    /**
     * Type names PHP parses as a class name but refuses when the class is loaded.
     */
    protected const RESERVED_NAMES = [
        'self', 'parent', 'static', 'int', 'float', 'bool', 'string', 'true', 'false', 'null', 'void', 'iterable', 'object', 'mixed', 'never',
    ];

    protected Filesystem $filesystem;

    protected string $modelClass;

    protected string $modelBaseName;

    protected string $entity;

    protected string $entities;

    protected string $appConfigName;

    protected string $tableName;

    /** @var array<int, array<string, mixed>> */
    protected array $columns = [];

    /**
     * The module directory, or null when the app lives in the project root.
     */
    protected ?string $moduleDir = null;

    protected ?string $resolvedResourceClass = null;

    public function __construct(Filesystem $filesystem)
    {
        parent::__construct();
        $this->filesystem = $filesystem;
    }

    /**
     * Run the steps of a generator; a refusal is one sentence.
     *
     * @param  Closure(): void  $steps
     */
    protected function generate(Closure $steps): int
    {
        try {
            $steps();
        } catch (Exception $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function resolveModelClass(string $name): ?string
    {
        $appModelsClass = 'App\\Models\\' . $name;
        $candidates = [];

        if (class_exists($appModelsClass)) {
            $candidates[] = $appModelsClass;
        }

        if (ModulesPath::projectUsesModules()) {
            $modulesPath = ModulesPath::absolute();

            if ($this->filesystem->isDirectory($modulesPath)) {
                foreach ($this->filesystem->directories($modulesPath) as $moduleDir) {
                    $composerPath = "{$moduleDir}/composer.json";
                    if (! $this->filesystem->exists($composerPath)) {
                        continue;
                    }

                    $composer = json_decode($this->filesystem->get($composerPath), true);
                    $autoload = $composer['autoload']['psr-4'] ?? [];

                    foreach (array_keys($autoload) as $ns) {
                        $candidate = $ns . 'Models\\' . $name;
                        if (class_exists($candidate) && ! in_array($candidate, $candidates)) {
                            $candidates[] = $candidate;
                        }
                    }
                }
            }
        }

        if (count($candidates) === 0) {
            return null;
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        return select(
            label: "Multiple models found for \"{$name}\". Which one should be used?",
            options: $candidates,
        );
    }

    protected function initializeFromModel(string $modelClass): int
    {
        $this->modelClass = $modelClass;

        if (! str_contains($this->modelClass, '\\')) {
            $resolved = $this->resolveModelClass($this->modelClass);

            if ($resolved === null) {
                $this->error("No model class found for \"{$this->modelClass}\" in App\\Models or module namespaces.");

                return self::FAILURE;
            }

            $this->modelClass = $resolved;
        }

        if (! class_exists($this->modelClass)) {
            $this->error("Class {$this->modelClass} does not exist.");

            return self::FAILURE;
        }

        if (! is_subclass_of($this->modelClass, Model::class)) {
            $this->error("{$this->modelClass} is not an Eloquent Model.");

            return self::FAILURE;
        }

        $this->modelBaseName = class_basename($this->modelClass);
        $this->entity = Str::kebab($this->modelBaseName);
        $this->entities = Str::plural($this->entity);
        $this->tableName = (new $this->modelClass())->getTable();

        return self::SUCCESS;
    }

    protected function initializeFromEntity(string $entity): void
    {
        $this->entity = Str::kebab($entity);
        $this->entities = Str::plural($this->entity);
        $this->modelBaseName = Str::studly($entity);
    }

    protected function selectApp(?string $preselectedApp = null): int
    {
        if ($preselectedApp) {
            $this->appConfigName = Str::lower($preselectedApp);
        } elseif (($modules = $this->generatorModules()) !== []) {
            $this->appConfigName = (string) select(label: 'Which module should this resource belong to?', options: $modules);
        } else {
            $apps = NoerdApp::where('is_active', true)->pluck('title', 'name')->toArray();

            if (empty($apps)) {
                $this->error('No active apps found in noerd_apps.');

                return self::FAILURE;
            }

            $this->appConfigName = Str::lower((string) (count($apps) === 1
                ? array_key_first($apps)
                : select(label: 'Which app should this resource belong to?', options: $apps)));
        }

        $this->resolveModuleTarget();

        return self::SUCCESS;
    }

    /**
     * Where a class goes; its name may start with a subfolder (`Reports/StockReport`).
     *
     * @param  list<class-string>  $imports
     * @return array{class: string, short: string, path: string, replacements: array<string, string>}
     *
     * @throws RuntimeException
     */
    protected function classTarget(string $folder, string $name, array $imports = []): array
    {
        $segments = array_map(Str::studly(...), preg_split('#[/\\\\]+#', mb_trim($name, '/\\ ')) ?: []);

        foreach ($segments as $segment) {
            $this->assertClassName($segment, $name);
        }

        $short = (string) array_last($segments);
        $shortNames = array_map(mb_strtolower(...), [$short, ...array_map(class_basename(...), $imports)]);

        if (count(array_unique($shortNames)) !== count($shortNames)) {
            throw new RuntimeException("[{$name}] cannot be generated as a class: it would use two classes of the same name (" . implode(', ', [$short, ...$imports]) . ').');
        }

        $class = implode('\\', [$this->moduleDir === null ? 'App' : $this->moduleNamespace(), $folder, ...$segments]);
        sort($imports, SORT_STRING | SORT_FLAG_CASE);

        return [
            'class' => $class,
            'short' => $short,
            'path' => ($this->moduleDir === null ? base_path('app') : "{$this->moduleDir}/src") . "/{$folder}/" . implode('/', $segments) . '.php',
            'replacements' => [
                '{{Namespace}}' => Str::beforeLast($class, '\\'),
                '{{Class}}' => $short,
                '{{imports}}' => implode("\n", array_map(fn(string $import): string => "use {$import};", $imports)),
            ],
        ];
    }

    protected function pagePath(string $name): string
    {
        return $this->moduleDir === null
            ? base_path(HostFrontend::PAGES . "/{$this->appConfigName}/{$name}.tsx")
            : "{$this->moduleDir}/" . HostFrontend::MODULE_FOLDER . "/pages/{$name}.tsx";
    }

    protected function moduleNamespace(): string
    {
        $composer = json_decode((string) $this->filesystem->get("{$this->moduleDir}/composer.json"), true);

        foreach ((array) ($composer['autoload']['psr-4'] ?? []) as $namespace => $path) {
            if (mb_rtrim((string) $path, '/') === 'src') {
                return mb_rtrim((string) $namespace, '\\');
            }
        }

        return Str::studly($this->appConfigName);
    }

    /**
     * Write files that are overwritten or kept together, returning the first one or ''.
     *
     * @param  array<string, string>  $files
     * @param  array<string, string>  $replacements
     */
    protected function writeStubs(array $files, array $replacements): string
    {
        $existing = array_values(array_filter(array_keys($files), fn(string $path): bool => $this->filesystem->exists($path)));

        if ($existing !== [] && ! $this->confirmOverwrite($existing)) {
            return '';
        }

        foreach ($files as $path => $stub) {
            $this->writeFile($path, $this->processStub($stub, $replacements));
        }

        return (string) array_key_first($files);
    }

    protected function routeFileDisplay(): string
    {
        return $this->moduleDir
            ? ModulesPath::relative() . "/{$this->appConfigName}/routes/{$this->appConfigName}-routes.php"
            : 'routes/web.php';
    }

    /**
     * @return list<string>
     */
    protected function yamlBasePaths(): array
    {
        $paths = [];

        if ($this->moduleDir) {
            $paths[] = "{$this->moduleDir}/app-configs/{$this->appConfigName}";
        }

        $paths[] = AppConfigsPath::absolute("{$this->appConfigName}");

        return $paths;
    }

    /**
     * Write a YAML file into every app-config copy, returning the first path or ''.
     */
    protected function writeYaml(string $relative, string $content): string
    {
        $written = '';

        foreach ($this->yamlBasePaths() as $base) {
            $path = "{$base}/{$relative}";

            if ($this->filesystem->exists($path) && ! $this->confirmOverwrite([$path])) {
                continue;
            }

            $this->writeFile($path, $content);

            $written = $written === '' ? $path : $written;
        }

        return $written;
    }

    protected function readColumns(): int
    {
        try {
            $allColumns = Schema::getColumns($this->tableName);
        } catch (Exception $e) {
            $this->error("Could not read columns for table '{$this->tableName}': " . $e->getMessage());

            return self::FAILURE;
        }

        $excluded = [...self::EXCLUDED_COLUMNS, ...$this->modelHiddenColumns()];
        $this->columns = [];
        $secrets = [];

        foreach ($allColumns as $column) {
            if (in_array($column['name'], $excluded, true)) {
                continue;
            }

            if (SecretNames::matches($column['name'])) {
                $secrets[] = $column['name'];

                continue;
            }

            $this->columns[] = $column;
        }

        if ($secrets !== []) {
            $this->warn('Left out of the YAML, they hold secrets: ' . implode(', ', $secrets) . '. Add a field for one by hand only when a person must enter it.');
        }

        if (empty($this->columns)) {
            $this->error('No columns found after filtering.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The columns the model hides, which no channel may show.
     *
     * @return list<string>
     */
    protected function modelHiddenColumns(): array
    {
        if (! isset($this->modelClass) || ! class_exists($this->modelClass)) {
            return [];
        }

        return array_values((new $this->modelClass())->getHidden());
    }

    protected function generateListYaml(): string
    {
        $lines = [];
        $entitiesHeadline = Str::headline($this->entities);
        $entityHeadline = Str::headline($this->entity);
        $lines[] = "title: {$entitiesHeadline}";
        array_push($lines, ...$this->accessLines());
        $lines[] = '#openRecord:';
        $lines[] = '  #as: show # edit | show';
        $lines[] = '  #in: page # modal | page';
        array_push($lines, ...self::CHANNEL_LINES);
        $lines[] = 'defaultSort:';
        $lines[] = '  field: id';
        $lines[] = '  direction: desc';
        $lines[] = 'actions:';
        $lines[] = "  - label: New {$entityHeadline}";
        $lines[] = "    route: {$this->resourceRouteName()}.create";
        $lines[] = '#enableBulkDelete: true';
        $lines[] = 'columns:';

        $listColumns = array_filter(
            $this->columns,
            fn(array $col): bool => ! $this->isJsonColumn($col),
        );

        $listColumns = array_slice(array_values($listColumns), 0, self::MAX_LIST_COLUMNS);

        foreach ($listColumns as $col) {
            $field = $col['name'];
            $type = $this->getListType($col['type'] ?? $col['type_name']);
            $label = Str::headline($field);
            $width = $this->guessColumnWidth($type);

            $lines[] = "  - field: {$field}";
            $lines[] = "    label: {$label}";
            $lines[] = "    width: {$width}";

            if ($type !== 'text') {
                $lines[] = "    type: {$type}";
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Write the resource class; a model whose resource is another class keeps it.
     */
    protected function createResourceDefinition(): void
    {
        $key = Str::snake($this->modelBaseName);
        $directory = app(ResourceDirectory::class);
        $existing = $this->existingResourceKey();

        if ($existing !== null) {
            $class = $directory->get($existing)?->resource;

            if ($class !== $this->resourceTarget($key)['class']) {
                $this->resolvedResourceClass = $class;
                $this->warn("{$this->modelClass} already has the resource [{$existing}] ({$class}): the pages use it, no second resource is written.");

                return;
            }
        } else {
            try {
                $taken = $directory->get($key);
            } catch (InvalidArgumentException) {
                $taken = null;
            }

            if ($taken !== null) {
                throw new RuntimeException("The key [{$key}] names the resource of {$taken->model} ({$taken->resource}): no resource was written for {$this->modelClass}.");
            }
        }

        $this->resolvedResourceClass = $this->writeResourceClass($key);
        $directory->forget();
    }

    /**
     * The name base of the resource routes: `{app}.{entities}`.
     */
    protected function resourceRouteName(): string
    {
        return "{$this->appConfigName}.{$this->entities}";
    }

    protected function createResourcePages(): void
    {
        foreach (['list' => $this->listPageFile(), 'detail' => $this->detailPageFile()] as $stub => $name) {
            $this->writeStubs([$this->pagePath($name) => "pages/{$stub}.stub"], []);
        }

        $this->reportPageRegistration();
    }

    protected function createPage(string $name): string
    {
        $target = $this->classTarget('CustomPages', $name, [Model::class, Tool::class, CustomPage::class, FormatHelper::class]);
        $this->initializeFromEntity($target['short']);

        $this->writeStubs([$target['path'] => 'custom.stub', $this->pagePath($target['short']) => 'pages/page.stub'], $target['replacements']);

        $this->writeYaml("custom/{$this->entity}.yml", implode("\n", [...$this->accessLines(), 'channels:', '  - screen', '']));

        $this->reportPageRegistration();

        return $target['class'];
    }

    /**
     * Name the line a module's noerd-module.ts lacks to register its pages.
     */
    protected function reportPageRegistration(): void
    {
        if ($this->moduleDir === null) {
            return;
        }

        $registration = "{$this->moduleDir}/" . HostFrontend::MODULE_SCRIPT;

        if (! $this->filesystem->exists($registration)) {
            $this->writeFile($registration, strtr($this->filesystem->get(StubPaths::resolve('module/noerd-module.stub')), [
                '{{module-name}}' => $this->appConfigName,
                '{{ModuleName}}' => Str::studly($this->appConfigName),
            ]));

            return;
        }

        if (! str_contains($this->filesystem->get($registration), 'pages.registerGlob')) {
            $this->warn("The module does not register its pages yet. Add to {$registration}:");
            $this->line("  api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: '{$this->appConfigName}' })");
        }
    }

    /**
     * @return list<string>
     */
    protected function accessLines(): array
    {
        return $this->appConfigName === 'setup'
            ? ['access: admin']
            : ['apps:', '  - ' . Str::upper($this->appConfigName)];
    }

    /**
     * Add the line of a class to the route file, unless the address or the class has one.
     *
     * @param  class-string  $class
     */
    protected function addRoute(string $path, string $name, string $class): void
    {
        $routeFile = $this->routeFilePath();
        $content = $this->filesystem->exists($routeFile)
            ? $this->filesystem->get($routeFile)
            : "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n";
        $short = class_basename($class);
        $isSetup = $this->appConfigName === 'setup';
        $address = $isSetup ? "RoutePrefix::path('setup') . '/{$path}'" : "'" . mb_rtrim("{$this->appConfigName}/{$path}", '/') . "'";

        if (str_contains($content, "noerd({$address},") || Route::has($name)
            || (str_contains($content, "use {$class};") && preg_match("/::noerd\\([^;]*\\b{$short}::class/", $content) === 1)) {
            $this->warn("Route '{$name}' already exists in {$this->routeFileDisplay()} — skipping.");

            return;
        }

        if (preg_match("/^use (?!" . preg_quote($class, '/') . ";)[^;]*\\\\{$short};/m", $content) === 1) {
            $short = "\\{$class}";
        } else {
            $content = $this->withRouteImport($content, $class);
        }

        $route = "Route::noerd({$address}, {$short}::class)" . ($isSetup ? "->name('{$name}')" : '') . ';';
        $content = $this->withRoute($isSetup ? $this->withRouteImport($content, RoutePrefix::class) : $content, $route);

        $this->assertParses($routeFile, $content);
        $this->filesystem->ensureDirectoryExists(dirname($routeFile));
        $this->filesystem->put($routeFile, $content);
        $this->line("<info>Route added:</info> {$route}");
    }

    /**
     * @param  class-string  $class
     */
    protected function addPageRoute(string $class): void
    {
        $this->addRoute($this->entity, $this->recordRouteName(), $class);
    }

    protected function createListYaml(): string
    {
        return $this->writeYaml("lists/{$this->entities}-list.yml", $this->generateListYaml());
    }

    protected function createDetailYaml(): string
    {
        return $this->writeYaml("details/{$this->entity}-detail.yml", $this->generateDetailYaml());
    }

    protected function addResourceRoutes(): void
    {
        $class = (string) $this->resolvedResourceClass;

        if ($class === '') {
            throw new RuntimeException("No resource class for {$this->modelClass}: no route was written.");
        }

        $this->addRoute($this->entities, $this->resourceRouteName(), $class);
    }

    protected function addResourceNavigation(): void
    {
        $this->addNavigation([
            'title' => Str::headline($this->entities),
            'route' => "{$this->resourceRouteName()}.index",
            'icon' => 'layers',
            'newRoute' => "{$this->resourceRouteName()}.create",
        ]);
    }

    protected function addPageNavigation(): void
    {
        $this->addNavigation(['title' => Str::headline($this->entity), 'route' => $this->recordRouteName(), 'icon' => 'layers']);
    }

    /**
     * Add the entry to every navigation copy.
     *
     * @param  array{title: string, route: string, icon: string, newRoute?: string}  $entry
     */
    protected function addNavigation(array $entry, bool $first = false): void
    {
        $paths = [];

        foreach ($this->yamlBasePaths() as $base) {
            $path = "{$base}/navigation.yml";
            $skip = $this->filesystem->exists($path) ? NavigationFile::obstacle($path, $entry) : 'missing';

            if ($skip === null) {
                $paths[] = $path;

                continue;
            }

            $this->warn(match ($skip) {
                NavigationFile::LISTED => "Navigation entry for '{$entry['route']}' already exists in {$path} — skipping.",
                NavigationFile::COMMENTED_OUT => "Navigation entry for '{$entry['route']}' is commented out in {$path} — skipping.",
                NavigationFile::UNREADABLE => "Not readable as a navigation: {$path} — skipping.",
                default => "Navigation file not found: {$path} — skipping.",
            });
        }

        if ($paths === [] || ! $this->confirmStep("Add the navigation entry {$entry['title']} ({$entry['route']}) to {$this->appConfigName}/navigation.yml?", true)) {
            return;
        }

        foreach ($paths as $path) {
            NavigationFile::add($path, $entry, first: $first) === NavigationFile::ADDED
                ? $this->line("<info>Navigation added to:</info> {$path}")
                : $this->warn("{$path} is written in a way that cannot be edited safely; add the entry by hand.");
        }
    }

    /**
     * A non-interactive run takes the default: the question would reach the prompt of the calling command.
     */
    protected function confirmStep(string $question, bool $default): bool
    {
        return $this->input->isInteractive() ? $this->confirm($question, $default) : $default;
    }

    /**
     * The rows of `fields:` for the columns, or an empty list.
     *
     * @return list<string>
     */
    protected function fieldLines(): array
    {
        $lines = [];

        foreach ($this->columns as $column) {
            if ($this->isJsonColumn($column)) {
                continue;
            }

            $name = $column['name'];
            $relationType = app(RelationFieldRegistryService::class)->typeForColumn($name);
            $type = $relationType ?? $this->getDetailType($column['type'] ?? $column['type_name']);
            $isRequired = ! $column['nullable'] && ($column['default'] ?? null) === null && ! ($column['auto_increment'] ?? false) && $type !== 'checkbox';

            $lines = [
                ...$lines,
                "  - field: {$name}",
                '    label: ' . Str::headline($relationType !== null ? Str::beforeLast($name, '_id') : $name),
                "    type: {$type}",
                ...($type === 'number' && str_contains(mb_strtolower((string) $column['type_name']), 'int') ? ['    format: integer'] : []),
                '    span: 6',
                ...($isRequired ? ['    required: true'] : []),
            ];
        }

        return $lines === [] ? ['fields: []'] : ['fields:', ...$lines];
    }

    /**
     * SQLite stores JSON as text, so the model's cast decides there.
     *
     * @param  array{name: string, type_name: string}  $column
     */
    protected function isJsonColumn(array $column): bool
    {
        if (in_array($this->normalizeDbType($column['type_name']), self::SKIPPED_TYPES, true)) {
            return true;
        }

        if (! isset($this->modelClass) || ! class_exists($this->modelClass)) {
            return false;
        }

        $cast = mb_strtolower((string) ((new $this->modelClass())->getCasts()[$column['name']] ?? ''));

        return in_array($cast, ['array', 'json', 'object', 'collection', 'encrypted:array', 'encrypted:json', 'encrypted:object', 'encrypted:collection'], true)
            || str_contains($cast, 'asarrayobject') || str_contains($cast, 'ascollection');
    }

    protected function getDetailType(string $dbType): string
    {
        $normalized = $this->normalizeDbType($dbType);

        if (isset(self::TYPE_MAP_DETAIL[$normalized])) {
            return self::TYPE_MAP_DETAIL[$normalized];
        }

        return self::LIST_TO_DETAIL_TYPE[ListColumnIntrospection::columnType($dbType) ?? ''] ?? 'text';
    }

    /**
     * The local modules a resource can be generated into.
     *
     * @return list<string>
     */
    private function generatorModules(): array
    {
        if (! ModulesPath::projectUsesModules() || ! $this->filesystem->isDirectory(ModulesPath::absolute())) {
            return [];
        }

        $modules = [];

        foreach ($this->filesystem->directories(ModulesPath::absolute()) as $moduleDir) {
            $name = basename($moduleDir);

            if ($this->filesystem->exists("{$moduleDir}/composer.json") && $this->filesystem->isDirectory("{$moduleDir}/app-configs/{$name}")) {
                $modules[] = $name;
            }
        }

        sort($modules);

        return $modules;
    }

    private function resolveModuleTarget(): void
    {
        $moduleDir = ModulesPath::absolute($this->appConfigName);

        if (! ModulesPath::projectUsesModules() || ! $this->filesystem->exists("{$moduleDir}/composer.json")) {
            $this->moduleDir = null;

            return;
        }

        $this->moduleDir = $moduleDir;
        $this->line('<comment>Target:</comment> module ' . ModulesPath::relative() . "/{$this->appConfigName}");
    }

    /**
     * Ask whether to overwrite existing files; a non-interactive run keeps them.
     *
     * @param  list<string>  $paths
     */
    private function confirmOverwrite(array $paths): bool
    {
        foreach ($paths as $path) {
            $this->warn("File already exists: {$path}");
        }

        $overwrite = $this->confirmStep(count($paths) === 1 ? 'Overwrite it?' : 'Overwrite them?', false);

        if (! $overwrite) {
            $this->line('<comment>Kept.</comment>');
        }

        return $overwrite;
    }

    private function writeFile(string $path, string $content): void
    {
        $this->assertParses($path, $content);

        $existed = $this->filesystem->exists($path);

        $this->filesystem->ensureDirectoryExists(dirname($path));
        $this->filesystem->put($path, $content);
        $this->line(($existed ? '<info>Overwritten:</info> ' : '<info>Created:</info> ') . $path);
    }

    private function routeFilePath(): string
    {
        return $this->moduleDir
            ? "{$this->moduleDir}/routes/{$this->appConfigName}-routes.php"
            : base_path('routes/web.php');
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function processStub(string $stub, array $replacements): string
    {
        return strtr($this->filesystem->get(StubPaths::resolve("resource/{$stub}")), [
            ...$replacements,
            '{{ModelTitle}}' => isset($this->entity) ? Str::headline($this->entity) : '',
        ]);
    }

    private function generateDetailYaml(): string
    {
        return implode("\n", [
            'title: ' . Str::headline($this->entity),
            ...$this->accessLines(),
            ...self::CHANNEL_LINES,
            ...$this->fieldLines(),
            '',
        ]);
    }

    private function existingResourceKey(): ?string
    {
        try {
            $directory = app(ResourceDirectory::class);
            $directory->forget();
            $keys = $directory->keysOfModel($this->modelClass);
        } catch (InvalidArgumentException) {
            return null;
        }

        foreach ($keys as $key) {
            if ($directory->get($key)?->ownsModel) {
                return $key;
            }
        }

        return $keys[0] ?? null;
    }

    /**
     * @return array{class: string, short: string, path: string, replacements: array<string, string>}
     */
    private function resourceTarget(string $key): array
    {
        return $this->classTarget('Resources', Str::studly($key) . 'Resource', [mb_ltrim($this->modelClass, '\\'), ModelResource::class]);
    }

    /**
     * Write the resource class and load it at once, before Composer knows the file.
     */
    private function writeResourceClass(string $key): string
    {
        $target = $this->resourceTarget($key);

        $this->writeStubs([$target['path'] => 'resource.stub'], [...$target['replacements'], '{{ModelShort}}' => class_basename($this->modelClass)]);

        if (! class_exists($target['class'])) {
            require_once $target['path'];
        }

        return $target['class'];
    }

    private function recordRouteName(): string
    {
        return "{$this->appConfigName}.{$this->entity}";
    }

    /**
     * @param  class-string  $class
     */
    private function withRouteImport(string $content, string $class): string
    {
        $class = mb_ltrim($class, '\\');

        if ($class === '') {
            throw new RuntimeException('No class to import into the route file.');
        }

        $import = "use {$class};";

        if (str_contains($content, $import)) {
            return $content;
        }

        $lastImport = '/^(use [^;]+;)(?![\s\S]*^use [^;]+;)/m';

        return preg_match($lastImport, $content) === 1
            ? (string) preg_replace_callback($lastImport, fn(array $match): string => "{$match[1]}\n{$import}", $content, 1)
            : (string) preg_replace('/^<\?php\s*/', "<?php\n\n{$import}\n\n", $content, 1);
    }

    /**
     * Refuse PHP or YAML that does not parse, so a generator never leaves the host unable to boot.
     *
     * @throws RuntimeException
     */
    private function assertParses(string $path, string $content): void
    {
        try {
            if (str_ends_with($path, '.php') && ! str_ends_with($path, '.blade.php')) {
                PhpToken::tokenize($content, TOKEN_PARSE);
            } elseif (str_ends_with($path, '.yml') || str_ends_with($path, '.yaml')) {
                Yaml::parse($content);
            }
        } catch (ParseError|ParseException $e) {
            throw new RuntimeException("Not written: {$path} would not parse ({$e->getMessage()}).", previous: $e);
        }
    }

    /**
     * Add the line to the file's group of the noerd middleware, or in one of its own.
     */
    private function withRoute(string $content, string $route): string
    {
        $group = '/^Route::(?:middleware\(\[\'noerd\'\]\)->group\(|group\(\[\'middleware\' => \[\'noerd\'\]\], )(?:static )?function \(\)(?:: void)? \{\n(?:(?!\}).*\n)*(?=\}\);)/m';

        return preg_match($group, $content) === 1
            ? (string) preg_replace_callback($group, fn(array $match): string => "{$match[0]}    {$route}\n", $content, 1)
            : mb_rtrim($content, "\n") . "\n\nRoute::middleware(['noerd'])->group(function (): void {\n    {$route}\n});\n";
    }

    /**
     * @throws RuntimeException
     */
    private function assertClassName(string $segment, string $name): void
    {
        try {
            $isValid = preg_match('/^[A-Z][A-Za-z0-9]*$/', $segment) === 1
                && ! in_array(mb_strtolower($segment), self::RESERVED_NAMES, true)
                && PhpToken::tokenize("<?php class {$segment} {}", TOKEN_PARSE) !== [];
        } catch (ParseError) {
            $isValid = false;
        }

        if (! $isValid) {
            throw new RuntimeException("[{$name}] cannot be generated as a class: start with a letter, use letters and digits only and no word PHP reserves.");
        }
    }

    private function listPageFile(): string
    {
        return Str::studly($this->entities) . 'List';
    }

    private function detailPageFile(): string
    {
        return Str::studly($this->entity) . 'Detail';
    }

    private function normalizeDbType(string $dbType): string
    {
        return mb_strtolower((string) preg_replace('/\(.*\)/', '', $dbType));
    }

    private function getListType(string $dbType): string
    {
        return ListColumnIntrospection::columnType($dbType) ?? 'text';
    }

    private function guessColumnWidth(string $yamlType): int
    {
        return match ($yamlType) {
            'bool' => 5,
            'number' => 8,
            'date', 'datetime', 'time' => 10,
            default => 15,
        };
    }
}
