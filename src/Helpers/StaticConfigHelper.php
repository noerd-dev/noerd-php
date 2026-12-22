<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Noerd\Contracts\LayoutOverridesContract;
use Noerd\Http\ResourceRoutes;
use Noerd\Models\NoerdApp;
use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\ResourceContext;
use Noerd\Services\DynamicNavigationRegistryService;
use Noerd\Services\FeatureRegistryService;
use Noerd\Services\RequestStateService;
use Noerd\Services\ScreenAccessService;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

final class StaticConfigHelper
{
    /**
     * Keyed by base_path(): one Pest process runs host and testbench tests with different module folders.
     *
     * @var array<string, array<string, array<int, string>>>
     */
    private static array $moduleSourceMappingCache = [];

    /** @var array<string, array{0: string, 1: array<mixed>}> */
    private static array $yamlCache = [];

    /**
     * Drop every request-scope memo.
     */
    public static function flushRuntimeCaches(): void
    {
        RequestStateService::forget('noerd.config');
        self::$yamlCache = [];
    }

    /**
     * The detail YAML of a component on a channel, with the tenant's layout overrides.
     *
     * @param  class-string|null  $modelClass
     * @return array<string, mixed>
     */
    public static function getComponentFields(string $component, ?string $modelClass = null, string $channel = ResourceContext::SCREEN): array
    {
        return self::formFields('detail', $component, $modelClass, $channel);
    }

    /**
     * @param  class-string|null  $modelClass
     * @return array<string, mixed>
     */
    public static function getDialogFields(string $dialog, ?string $modelClass = null, string $channel = ResourceContext::SCREEN): array
    {
        return self::formFields('dialog', $dialog, $modelClass, $channel);
    }

    /**
     * Whether a screen exists on a channel; null when there is no file at all.
     *
     * @param  'list'|'detail'|'dialog'  $viewType
     */
    public static function opensOn(string $viewType, string $component, string $channel): ?bool
    {
        if ($viewType === 'list') {
            $files = self::listFiles($component);

            return $files === [] ? null : array_any($files, fn(string $path): bool => self::countsOn($path, $channel));
        }

        $path = self::pathOf($viewType, $component);

        return $path === null ? null : self::countsOn($path, $channel);
    }

    /**
     * The settings YAML of a settings page, without layout overrides.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public static function getSettingsFields(string $component): array
    {
        $yamlPath = self::pathOf('settings', $component);

        if ($yamlPath === null) {
            self::warnMissing('settings', $component);

            return [];
        }

        $config = self::withSafeFieldNames(self::parseYamlFile($yamlPath), $component);
        $config['theme'] = 'settings';

        return $config;
    }

    /**
     * The YAML of a list or of one of its views (`{list}--{view}`) on a channel, with the tenant's layout overrides.
     *
     * @param  class-string|null  $modelClass
     * @return array<string, mixed>
     */
    public static function getListConfig(string $component, ?string $modelClass = null, string $channel = ResourceContext::SCREEN): array
    {
        $base = Str::before($component, '--');
        $files = self::listFiles($base);
        $path = $files[str_contains($component, '--') ? Str::after($component, '--') : 'default'] ?? $files['default'] ?? null;

        if ($path === null) {
            self::warnMissing('list', $component);

            return [];
        }

        return self::countsOn($path, $channel)
            ? self::applyOverrides('list', ComponentNaming::bareName($component), self::readFor($path, $channel), $modelClass)
            : [];
    }

    /**
     * The path of a list or detail YAML of an explicit app.
     */
    public static function resolveConfigPath(string $app, string $viewType, string $component): ?string
    {
        $subPath = self::folderOf($viewType) . DIRECTORY_SEPARATOR
            . ($viewType === 'list' ? ComponentNaming::bareName($component) : ComponentNaming::detailSubPath($component)) . '.yml';

        foreach (self::rootsOf($app) as $root) {
            if (YamlCache::exists($path = $root . DIRECTORY_SEPARATOR . $subPath) ?? file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function moduleSourcePathsForApp(string $app): array
    {
        return self::getModuleSourcePaths($app);
    }

    /**
     * The navigation of the selected app with the `source:` blocks expanded.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function getNavigationStructure(): ?array
    {
        $runtime = &RequestStateService::bucket('noerd.config');

        $currentApp = self::getCurrentApp();

        if (! $currentApp) {
            return null;
        }

        $cacheKey = 'navigation.' . self::runtimeContextKey();
        if (array_key_exists($cacheKey, $runtime)) {
            return $runtime[$cacheKey];
        }

        return $runtime[$cacheKey] = self::buildNavigationStructure($currentApp);
    }

    /**
     * Whether the navigation of the selected app — or of the given app — links a route as a page.
     */
    public static function navigationLinksRoute(string $routeName, ?string $app = null): bool
    {
        $route = Route::getRoutes()->getByName($routeName);
        $path = $route === null || $route->parameterNames() !== [] ? null : '/' . mb_ltrim($route->uri(), '/');
        $app = $app === null ? null : mb_strtolower($app);
        $blocks = $app === null ? self::getNavigationStructure() : (preg_match('/^[a-z0-9_-]+$/', $app) === 1 ? self::buildNavigationStructure($app) : null);

        foreach ($blocks ?? [] as $block) {
            if (($block['route'] ?? null) === $routeName) {
                return true;
            }

            foreach ((array) ($block['entries'] ?? []) as $navi) {
                if (! is_array($navi)) {
                    continue;
                }

                if (($navi['route'] ?? null) === $routeName
                    || ($path !== null && is_string($navi['url'] ?? null) && parse_url($navi['url'], PHP_URL_PATH) === $path)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function getCurrentApp(): ?string
    {
        $selectedApp = TenantHelper::getSelectedApp();

        return $selectedApp ? mb_strtolower($selectedApp) : null;
    }

    /**
     * @internal Test API.
     */
    public static function clearModuleSourceCache(): void
    {
        self::$moduleSourceMappingCache = [];
    }

    /**
     * The views of a list on a channel by key, the default first: its YAML files and those the tenant stored.
     *
     * @return array<string, array{key: string, app: string, appLabel: string, title: string}>
     */
    public static function getListViews(string $component, ?string $app = null, string $channel = ResourceContext::SCREEN): array
    {
        $app = mb_strtolower($app ?? self::folderFor($component) ?? '');
        $titles = [];

        foreach (self::listFiles($component, $app) as $key => $path) {
            if (! self::countsOn($path, $channel)) {
                continue;
            }

            try {
                $titles[$key] = (string) (self::parseYamlFile($path)['title'] ?? $key);
            } catch (Throwable) {
                if ($key === 'default') {
                    $titles[$key] = $key;
                }
            }
        }

        $resolver = self::layoutOverrides();
        $bareName = ComponentNaming::bareName($component);

        if (isset($titles['default'])) {
            $titles += $resolver?->listViews($bareName) ?? [];
        }

        $label = $titles === [] ? '' : self::appLabel($app);
        $views = [];

        foreach ($titles as $key => $title) {
            $views[$key] = ['key' => (string) $key, 'app' => $app, 'appLabel' => $label, 'title' => (string) $title];
        }

        return $resolver?->filterListViews($bareName, $views) ?? $views;
    }

    public static function folderOf(string $viewType): string
    {
        return match ($viewType) {
            'detail' => 'details',
            'dialog' => 'dialogs',
            'settings' => 'settings',
            'custom' => 'custom',
            'dashboard' => 'dashboards',
            default => 'lists',
        };
    }

    /**
     * Parse a YAML file once per process until it changes on disk.
     *
     * @return array<mixed>
     */
    public static function parseYamlFile(string $path): array
    {
        if (($cached = YamlCache::get($path)) !== null) {
            return $cached;
        }

        // mtime alone misses a rewrite within the same second.
        $stat = @stat($path);
        $version = $stat ? $stat['mtime'] . ':' . $stat['size'] : '0';
        $entry = self::$yamlCache[$path] ?? null;
        if ($entry !== null && $entry[0] === $version) {
            return $entry[1];
        }

        try {
            $parsed = Yaml::parse(file_get_contents($path) ?: '');
        } catch (ParseException $exception) {
            $exception->setParsedFile($path);

            throw $exception;
        }

        $parsed = is_array($parsed) ? $parsed : [];
        self::$yamlCache[$path] = [$version, $parsed];

        return $parsed;
    }

    /**
     * The title of a tenant app by the name of its folder.
     */
    public static function appLabel(string $app): string
    {
        return self::appLabels()[$app] ?? Str::ucfirst($app);
    }

    /**
     * @param  'detail'|'dialog'  $viewType
     * @param  class-string|null  $modelClass
     * @return array<string, mixed>
     */
    private static function formFields(string $viewType, string $component, ?string $modelClass, string $channel): array
    {
        $path = self::pathOf($viewType, $component);

        if ($path === null) {
            self::warnMissing($viewType, $component);

            return [];
        }

        if (! self::countsOn($path, $channel)) {
            return [];
        }

        $fields = self::withSafeFieldNames(
            self::applyOverrides('detail', ComponentNaming::withoutNamespace($component), self::readFor($path, $channel), $modelClass),
            $component,
        );

        return $channel === ResourceContext::SCREEN ? self::withSystemTheme($fields) : $fields;
    }

    /**
     * The app folder a component reads: the one its namespace names, else that of the selected app.
     */
    private static function folderFor(string $component): ?string
    {
        return ComponentNaming::ownerApp($component) ?? self::getCurrentApp();
    }

    private static function pathOf(string $viewType, string $component): ?string
    {
        $app = self::folderFor($component);

        return $app === null ? null : self::resolveConfigPath($app, $viewType, $component);
    }

    /**
     * The files of a list by view key, the list itself as `default`.
     *
     * @return array<string, string>
     */
    private static function listFiles(string $component, ?string $app = null): array
    {
        $app ??= self::folderFor($component);
        $name = ComponentNaming::bareName($component);
        $files = [];

        foreach ($app === null ? [] : self::rootsOf($app) as $root) {
            $default = "{$root}/lists/{$name}.yml";
            $files += (YamlCache::exists($default) ?? file_exists($default)) ? ['default' => $default] : [];
            $views = YamlCache::filesStartingWith("{$root}/lists", "{$name}--") ?? (glob("{$root}/lists/{$name}--*.yml") ?: []);

            foreach ($views as $file) {
                $files[Str::afterLast(basename($file, '.yml'), '--')] ??= $file;
            }
        }

        unset($files['']);
        ksort($files);

        return isset($files['default']) ? ['default' => $files['default'], ...$files] : $files;
    }

    /**
     * Where the YAMLs of an app lie: the project's copy counts whole, before the module's.
     *
     * @return list<string>
     */
    private static function rootsOf(string $app): array
    {
        // The app may come from a component name or a view the client sent.
        return preg_match('/^[A-Za-z0-9_-]+$/', $app) === 1
            ? [AppConfigsPath::absolute("{$app}"), ...self::getModuleSourcePaths($app)]
            : [];
    }

    private static function warnMissing(string $viewType, string $component): void
    {
        $name = $viewType === 'list' ? ComponentNaming::bareName($component) : ComponentNaming::detailSubPath($component);

        Log::warning(sprintf('Config file not found: %s/%s.yml (app: %s)', self::folderOf($viewType), $name, self::folderFor($component)));
    }

    /**
     * @return array<string, mixed>
     */
    private static function readFor(string $path, string $channel): array
    {
        return ScreenChannels::narrow(self::parseYamlFile($path), $channel);
    }

    /**
     * A file that cannot be parsed counts, so whoever reads it reports the mistake.
     */
    private static function countsOn(string $path, string $channel): bool
    {
        try {
            $config = self::parseYamlFile($path);
        } catch (ParseException) {
            return true;
        }

        return in_array($channel, ScreenChannels::of($config, $path), true);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private static function buildNavigationStructure(string $currentApp): ?array
    {
        $yamlPath = AppConfigsPath::absolute("{$currentApp}/navigation.yml");

        if (! file_exists($yamlPath)) {
            return null;
        }

        $blocks = self::parseYamlFile($yamlPath)['blocks'] ?? null;

        return is_array($blocks) ? self::processDynamicNavigation(array_values(array_filter($blocks, 'is_array'))) : null;
    }

    private static function runtimeContextKey(): string
    {
        // The user id matters: app permissions filter the allowed folders per user.
        return (TenantHelper::currentTenantId() ?? 0) . '|' . (self::getCurrentApp() ?? '') . '|' . (NoerdAuth::id() ?? 0);
    }

    /**
     * @return array<string, string>
     */
    private static function appLabels(): array
    {
        $runtime = &RequestStateService::bucket('noerd.config');

        $cacheKey = 'appLabels.' . (TenantHelper::currentTenantId() ?? 0);

        return $runtime[$cacheKey] ??= (function (): array {
            $labels = ['setup' => __('Setup')];

            foreach (self::tenantAppRows()->pluck('title', 'name') as $name => $title) {
                $labels[mb_strtolower((string) $name)] = (string) $title;
            }

            return $labels;
        })();
    }

    /**
     * Apply the layout overrides; $component must be the key without its namespace.
     *
     * @param  array<string, mixed>  $config
     * @param  class-string|null  $modelClass
     * @return array<string, mixed>
     */
    private static function applyOverrides(string $viewType, string $component, array $config, ?string $modelClass = null): array
    {
        return self::layoutOverrides()?->apply($viewType, $component, $config, $modelClass) ?? $config;
    }

    /**
     * Drop fields whose name is no safe binding path; layout overrides are data a tenant stored.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function withSafeFieldNames(array $config, string $component): array
    {
        if (! isset($config['fields']) || ! is_array($config['fields'])) {
            return $config;
        }

        $config['fields'] = LayoutFields::withoutUnsafeNames(
            $config['fields'],
            fn(string $name) => Log::warning("Field with an unsafe name dropped from the layout of {$component}.", ['name' => $name]),
        );

        return $config;
    }

    private static function layoutOverrides(): ?LayoutOverridesContract
    {
        return app()->bound(LayoutOverridesContract::class) ? app(LayoutOverridesContract::class) : null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function withSystemTheme(array $config): array
    {
        return [...$config, 'theme' => ThemeHelper::current()];
    }

    /**
     * @return \Illuminate\Support\Collection<int, NoerdApp>
     */
    private static function tenantAppRows(): \Illuminate\Support\Collection
    {
        $runtime = &RequestStateService::bucket('noerd.config');

        $cacheKey = 'tenantAppRows.' . (TenantHelper::currentTenantId() ?? 0);

        return $runtime[$cacheKey]
            ??= TenantHelper::getSelectedTenant()?->tenantApps()->get() ?? collect();
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private static function processDynamicNavigation(array $blocks): array
    {
        $dynamicNavigationRegistryService = app(DynamicNavigationRegistryService::class);
        $processed = [];

        foreach ($blocks as $block) {
            $source = $block['source'] ?? null;
            $provider = is_string($source) ? $dynamicNavigationRegistryService->get($source) : null;

            if ($provider !== null) {
                $block['entries'] = self::onlyNamed($provider->items(), $block['only'] ?? null);

                if ($block['entries'] === []) {
                    continue;
                }
            }

            unset($block['source'], $block['only']);
            $block['entries'] = self::filterNavigationByConfig(is_array($block['entries'] ?? null) ? $block['entries'] : []);
            $processed[] = $block;
        }

        return $processed;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private static function onlyNamed(array $items, mixed $only): array
    {
        if ($only === null) {
            return $items;
        }

        $byKey = array_column($items, null, 'key');

        return array_values(array_filter(array_map(fn(mixed $key): ?array => $byKey[(string) $key] ?? null, (array) $only)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $navigations
     * @return list<array<string, mixed>>
     */
    private static function filterNavigationByConfig(array $navigations): array
    {
        return array_values(array_filter($navigations, function ($nav) {
            if (isset($nav['showIfFeature']) && ! app(FeatureRegistryService::class)->enabled((string) $nav['showIfFeature'])) {
                return false;
            }

            if (($nav['access'] ?? null) === 'superAdmin' && ! AccessHelper::isSuperAdmin()) {
                return false;
            }

            return self::navigationTargetExists($nav);
        }));
    }

    /**
     * A stale entry of an uninstalled module's route must not take the sidebar down.
     *
     * @param  array<string, mixed>  $nav
     */
    private static function navigationTargetExists(array $nav): bool
    {
        if (isset($nav['url'])) {
            return true;
        }

        $routeName = $nav['route'] ?? '';

        return $routeName !== '' && Route::has($routeName) && ResourceRoutes::opens($routeName) && app(ScreenAccessService::class)->allowsRoute($routeName);
    }

    /**
     * @return array<int, string>
     */
    private static function getModuleSourcePaths(string $appKey): array
    {
        $mapping = self::getModuleSourceMapping();

        $paths = [];
        foreach ($mapping[$appKey] ?? [] as $module) {
            $sourcePath = ModulesPath::absolute("{$module}/app-configs/{$appKey}");
            if (YamlCache::active() || is_dir($sourcePath)) {
                $paths[] = $sourcePath;
            }
        }

        return $paths;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function getModuleSourceMapping(): array
    {
        $basePath = base_path();

        if (isset(self::$moduleSourceMappingCache[$basePath])) {
            return self::$moduleSourceMappingCache[$basePath];
        }

        if (($cached = YamlCache::modules()) !== null) {
            return self::$moduleSourceMappingCache[$basePath] = $cached;
        }

        $mappings = [];
        $appModulesPath = ModulesPath::absolute();

        if (! is_dir($appModulesPath)) {
            return self::$moduleSourceMappingCache[$basePath] = $mappings;
        }

        $modules = scandir($appModulesPath);
        foreach ($modules as $module) {
            if ($module === '.' || $module === '..') {
                continue;
            }

            $appConfigsPath = $appModulesPath . DIRECTORY_SEPARATOR . $module . DIRECTORY_SEPARATOR . 'app-configs';
            if (! is_dir($appConfigsPath)) {
                continue;
            }

            $appKeys = scandir($appConfigsPath);
            foreach ($appKeys as $appKey) {
                if ($appKey === '.' || $appKey === '..') {
                    continue;
                }

                $fullPath = $appConfigsPath . DIRECTORY_SEPARATOR . $appKey;
                if (is_dir($fullPath)) {
                    $mappings[$appKey][] = $module;
                }
            }
        }

        return self::$moduleSourceMappingCache[$basePath] = $mappings;
    }
}
