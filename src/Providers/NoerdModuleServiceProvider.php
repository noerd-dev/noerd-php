<?php

declare(strict_types=1);

namespace Noerd\Providers;

use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use LogicException;
use Noerd\Data\FieldTypeDefinition;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ResourceExtension;
use Noerd\Resources\ResourceExtensionFactory;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\DemoSeederRegistryService;
use Noerd\Services\FeatureRegistryService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\YamlSchemaService;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsRegistry;
use ReflectionClass;

/**
 * The service provider of a noerd module; its plumbing follows from the module key and root.
 */
abstract class NoerdModuleServiceProvider extends ServiceProvider
{
    /**
     * The view namespace, the route file and the config publish tag.
     */
    protected string $moduleKey = '';

    /**
     * @var list<class-string<\Illuminate\Console\Command>>
     */
    protected array $commands = [];

    /**
     * @var list<string>
     */
    protected array $configs = [];

    /**
     * The demo seeders, in dependency order.
     *
     * @var list<class-string<Seeder>>
     */
    protected array $seeders = [];

    /**
     * Null: the provider's namespace with `Resources` in place of `Providers`.
     */
    protected ?string $resourceNamespace = null;

    public function register(): void
    {
        foreach ($this->configs as $name) {
            $this->mergeConfigFrom($this->modulePath("config/{$name}.php"), $name);
        }

        $this->app->singletonIf(ResourceDirectory::class);
        $this->app->make(ResourceDirectory::class)->addNamespace($this->resourceNamespace());

        $this->app->singletonIf(SettingsRegistry::class);
        foreach ($this->settings() as $key => $settings) {
            $this->app->make(SettingsRegistry::class)->register($key, $settings);
        }

        $this->registerModule();
    }

    public function boot(): void
    {
        $key = $this->moduleKey();

        if (is_dir($migrations = $this->modulePath('database/migrations'))) {
            $this->loadMigrationsFrom($migrations);
        }

        if (is_dir($views = $this->modulePath('resources/views'))) {
            $this->loadViewsFrom($views, $key);
        }

        if (is_dir($lang = $this->modulePath('resources/lang'))) {
            $this->loadJsonTranslationsFrom($lang);
            $this->loadTranslationsFrom($lang, $key);
        }

        foreach ($this->routeFiles() as $routeFile) {
            if (is_file($routeFile)) {
                $this->loadRoutesFrom($routeFile);
            }
        }

        if ($this->app->runningInConsole()) {
            $publishable = [];
            foreach ($this->configs as $name) {
                $publishable[$this->modulePath("config/{$name}.php")] = config_path("{$name}.php");
            }
            if ($publishable !== []) {
                $this->publishes($publishable, "{$key}-config");
            }

            if ($this->commands !== []) {
                $this->commands($this->commands);
            }
        }

        $relationFields = $this->relationFields();
        if ($relationFields !== []) {
            $registry = $this->app->make(RelationFieldRegistryService::class);
            foreach ($relationFields as $type => $definition) {
                $registry->register($type, $definition);
            }
        }

        $fieldTypes = $this->fieldTypes();
        if ($fieldTypes !== []) {
            $registry = $this->app->make(FieldTypeRegistryService::class);
            foreach ($fieldTypes as $type => $definition) {
                $registry->register($type, $definition);
            }
        }

        $picklists = $this->picklists();
        if ($picklists !== []) {
            $registry = $this->app->make(PicklistRegistryService::class);
            foreach ($picklists as $name => $provider) {
                $registry->register($name, $provider);
            }
        }

        foreach ($this->yamlKeys() as $definition => $keys) {
            $this->app->make(YamlSchemaService::class)->extend($definition, $keys);
        }

        foreach ($this->features() as $name => $enabled) {
            $this->app->make(FeatureRegistryService::class)->register($name, $enabled);
        }

        if ($this->seeders !== []) {
            $composerFile = $this->modulePath('composer.json');
            $composer = is_file($composerFile) ? (json_decode((string) file_get_contents($composerFile), true) ?: []) : [];
            $this->app->make(DemoSeederRegistryService::class)->add(
                $this->seeders,
                (string) ($composer['name'] ?? static::class),
                array_keys($composer['require'] ?? []),
            );
        }

        $resourceExtensions = $this->resourceExtensions();
        if ($resourceExtensions !== []) {
            $registry = $this->app->make(ResourceRegistry::class);
            foreach ($resourceExtensions as $type => $extensions) {
                foreach ((array) $extensions as $extension) {
                    $registry->extend($type, $extension);
                }
            }
        }

        $this->bootModule();
    }

    /**
     * Register the module's container bindings.
     */
    protected function registerModule(): void
    {
        // Intentionally empty.
    }

    /**
     * Boot the module's listeners, registrations and schedules.
     */
    protected function bootModule(): void
    {
        // Intentionally empty.
    }

    /**
     * @return array<string, RelationFieldDefinition>
     */
    protected function relationFields(): array
    {
        return [];
    }

    /**
     * @return array<string, FieldTypeDefinition>
     */
    protected function fieldTypes(): array
    {
        return [];
    }

    /**
     * @return array<string, callable>
     */
    protected function picklists(): array
    {
        return [];
    }

    /**
     * The keys the module's field types and cells read in a YAML, as JSON Schema by definition (`field`, `column`).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    protected function yamlKeys(): array
    {
        return [];
    }

    /**
     * The features a navigation entry may name in `showIfFeature:`.
     *
     * @return array<string, Closure(): bool>
     */
    protected function features(): array
    {
        return [];
    }

    /**
     * @return array<string, class-string<Settings>|class-string<\Illuminate\Database\Eloquent\Model>>
     */
    protected function settings(): array
    {
        return [];
    }

    /**
     * What the module adds to resources of other modules; `'*'` extends every type.
     *
     * @return array<string, class-string<ResourceExtension>|class-string<ResourceExtensionFactory>|list<class-string<ResourceExtension>>>
     */
    protected function resourceExtensions(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    protected function routeFiles(): array
    {
        return [$this->modulePath("routes/{$this->moduleKey()}-routes.php")];
    }

    /**
     * The directory holding the module's composer.json.
     */
    protected function moduleRoot(): string
    {
        return dirname((string) (new ReflectionClass($this))->getFileName(), 3);
    }

    protected function modulePath(string $relative): string
    {
        return $this->moduleRoot() . '/' . mb_ltrim($relative, '/');
    }

    protected function moduleKey(): string
    {
        if ($this->moduleKey === '') {
            throw new LogicException(sprintf('%s must declare its $moduleKey.', static::class));
        }

        return $this->moduleKey;
    }

    protected function resourceNamespace(): string
    {
        if ($this->resourceNamespace !== null) {
            return $this->resourceNamespace;
        }

        $namespace = Str::beforeLast(static::class, '\\');

        return (str_ends_with($namespace, '\\Providers') ? Str::beforeLast($namespace, '\\') : $namespace) . '\\Resources';
    }
}
