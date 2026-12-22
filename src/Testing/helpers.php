<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Assert;

if (! function_exists('extractRequiredLayoutFields')) {
    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<int, string>
     */
    function extractRequiredLayoutFields(array $fields): array
    {
        $required = [];

        foreach ($fields as $field) {
            if (($field['type'] ?? null) === 'block') {
                $required = array_merge(
                    $required,
                    extractRequiredLayoutFields($field['fields'] ?? []),
                );

                continue;
            }

            if (($field['required'] ?? false) && isset($field['field'])) {
                $required[] = $field['field'];
            }
        }

        return $required;
    }
}

if (! function_exists('validDetailPayload')) {
    /**
     * A valid form payload from the model factory, merged with the overrides; dates as the gateway takes them.
     *
     * @param  class-string  $modelClass
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    function validDetailPayload(string $modelClass, array $overrides = []): array
    {
        $model = $modelClass::factory()->make($overrides);

        $except = array_values(array_unique(array_filter([
            $model->getKeyName(),
            $model->getCreatedAtColumn(),
            $model->getUpdatedAtColumn(),
            method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : 'deleted_at',
        ])));

        $payload = Arr::except($model->toArray(), $except);

        foreach ($model->getCasts() as $key => $cast) {
            $value = array_key_exists($key, $payload) ? $model->getAttribute($key) : null;

            if ($value instanceof DateTimeInterface) {
                $payload[$key] = preg_match('/^(immutable_)?date(:|$)/', (string) $cast) === 1 ? $value->format('Y-m-d') : $value->format('Y-m-d H:i:s');
            }
        }

        return array_merge($payload, $overrides);
    }
}

if (! function_exists('ensureTenantApp')) {
    /**
     * Get the noerd_apps row of a module key (route = lowercase key), created when missing.
     *
     * @param  array<string, mixed>  $attributes
     */
    function ensureTenantApp(string $appKey, array $attributes = []): \Noerd\Models\NoerdApp
    {
        return \Noerd\Models\NoerdApp::query()->firstOrCreate(
            ['name' => mb_strtoupper($appKey)],
            array_merge([
                'title' => \Illuminate\Support\Str::headline(mb_strtolower($appKey)),
                'icon' => 'lucide:layers',
                'route' => mb_strtolower($appKey),
                'is_active' => true,
            ], $attributes),
        );
    }
}

if (! function_exists('createNoerdUserForApp')) {
    /**
     * Create a user on a fresh tenant that runs the app, with tenant and app selected.
     *
     * @param  array<string, mixed>  $tenantAttributes
     * @param  array<string, mixed>  $appAttributes
     */
    function createNoerdUserForApp(
        string $appKey,
        array $tenantAttributes = [],
        BackedEnum|string|null $profile = null,
        array $appAttributes = [],
    ): \Noerd\Models\NoerdUser {
        $tenant = \Noerd\Models\NoerdTenant::factory()->create($tenantAttributes);
        $app = ensureTenantApp($appKey, $appAttributes);
        $tenant->assignApp($app);

        $user = \Noerd\Models\NoerdUser::factory()->create(['selected_tenant_id' => $tenant->id]);
        $tenant->addMember($user, $profile instanceof BackedEnum ? (string) $profile->value : $profile);

        \Noerd\Helpers\TenantHelper::setSelectedTenantId($tenant->id);
        \Noerd\Helpers\TenantHelper::setSelectedApp((string) $app->name);

        return $user;
    }
}

if (! function_exists('actingAsNoerdUserForApp')) {
    /**
     * Create the user of createNoerdUserForApp() and sign it in on the noerd guard.
     *
     * @param  array<string, mixed>  $tenantAttributes
     * @param  array<string, mixed>  $appAttributes
     */
    function actingAsNoerdUserForApp(
        string $appKey,
        array $tenantAttributes = [],
        BackedEnum|string|null $profile = null,
        array $appAttributes = [],
    ): \Noerd\Models\NoerdUser {
        $user = createNoerdUserForApp($appKey, $tenantAttributes, $profile, $appAttributes);

        $user->wasRecentlyCreated = false;
        $auth = app('auth');
        $auth->guard(\Noerd\Helpers\NoerdAuth::GUARD)->setUser($user);
        $auth->shouldUse(\Noerd\Helpers\NoerdAuth::GUARD);

        return $user;
    }
}

if (! function_exists('appConfigsPath')) {
    /**
     * A path into the app configs the code reads: in a test a fresh copy of the shipped ones, never the project's.
     */
    function appConfigsPath(string $path = ''): string
    {
        return \Noerd\Helpers\AppConfigsPath::absolute($path);
    }
}

if (! function_exists('writeScreenYaml')) {
    /**
     * Write the YAML of a screen into the app configs of its owner app, open to every member and channel unless named.
     *
     * @param  array<string, mixed>  $config
     * @param  'list'|'detail'|'dialog'|'settings'|'dashboard'  $viewType
     */
    function writeScreenYaml(string $component, array $config = [], string $viewType = 'list'): string
    {
        $app = \Noerd\Helpers\ComponentNaming::ownerApp($component)
            ?? throw new InvalidArgumentException("The component [{$component}] names no app: write `{app}::{name}`.");
        $folder = ['list' => 'lists', 'detail' => 'details', 'dialog' => 'dialogs', 'settings' => 'settings', 'dashboard' => 'dashboards'][$viewType];
        $subPath = in_array($viewType, ['list', 'dashboard'], true) ? \Noerd\Helpers\ComponentNaming::bareName($component) : \Noerd\Helpers\ComponentNaming::detailSubPath($component);
        $path = \Noerd\Helpers\AppConfigsPath::absolute("{$app}/{$folder}/{$subPath}.yml");

        \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($path));
        \Illuminate\Support\Facades\File::put($path, \Symfony\Component\Yaml\Yaml::dump([
            'title' => 'Zz',
            ...(\Noerd\Data\ScreenAccess::namedIn($config) ? [] : ['access' => \Noerd\Data\ScreenAccess::MEMBERS]),
            ...(array_key_exists(\Noerd\Resources\Definition\ScreenChannels::KEY, $config) ? [] : [\Noerd\Resources\Definition\ScreenChannels::KEY => $viewType === 'dashboard' ? ['screen'] : \Noerd\Resources\Definition\ScreenChannels::NAMES]),
            ...$config,
        ], 10, 2));

        return $path;
    }
}

if (! function_exists('fakeScreenLayout')) {
    /**
     * Show keys of the test instead of those of a shipped list or form YAML (`crm::leads-list`), for this test only.
     *
     * @param  array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>  $layout
     */
    function fakeScreenLayout(string $component, array|Closure $layout): void
    {
        $binding = \Noerd\Contracts\LayoutOverridesContract::class;
        $current = app()->bound($binding) ? app($binding) : null;
        $fake = $current instanceof \Noerd\Testing\FakeLayouts ? $current : new \Noerd\Testing\FakeLayouts($current);
        $fake->add(\Noerd\Helpers\ComponentNaming::bareName($component), $layout instanceof Closure ? $layout : fn(array $config): array => [...$config, ...$layout]);

        app()->instance($binding, $fake);
    }
}

if (! function_exists('putScreenYaml')) {
    /**
     * Write a screen YAML composed as text, adding every channel when it names none.
     */
    function putScreenYaml(string $path, string $yaml): void
    {
        if (preg_match('/^channels:/m', $yaml) !== 1) {
            $channels = array_map(fn(string $channel): string => "  - {$channel}\n", \Noerd\Resources\Definition\ScreenChannels::NAMES);
            $yaml = mb_rtrim($yaml, "\n") . "\nchannels:\n" . implode('', $channels);
        }

        \Illuminate\Support\Facades\File::put($path, $yaml);
    }
}

if (! function_exists('allowOnlyReading')) {
    /**
     * Refuse every write, create, delete and named action for everybody, admins included.
     */
    function allowOnlyReading(): void
    {
        foreach ([
            \Noerd\Helpers\AccessHelper::OBJECT_WRITE_GATE,
            \Noerd\Helpers\AccessHelper::OBJECT_CREATE_GATE,
            \Noerd\Helpers\AccessHelper::OBJECT_DELETE_GATE,
            \Noerd\Helpers\AccessHelper::ACTION_GATE,
        ] as $gate) {
            \Illuminate\Support\Facades\Gate::define($gate, fn(mixed ...$arguments): bool => false);
        }
    }
}

if (! function_exists('forgetWrittenProvisioningMigrations')) {
    /**
     * Delete the migrations this test process wrote through ProvisioningMigration.
     */
    function forgetWrittenProvisioningMigrations(): void
    {
        foreach (\Noerd\Helpers\ProvisioningMigration::written() as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

if (! function_exists('inTenant')) {
    /**
     * Run the callback inside the tenant's context.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    function inTenant(\Noerd\Models\NoerdTenant|int $tenant, Closure $callback): mixed
    {
        return \Noerd\Services\TenantContextService::run($tenant instanceof \Noerd\Models\NoerdTenant ? (int) $tenant->getKey() : $tenant, $callback);
    }
}

if (! function_exists('noerdModuleSourceFiles')) {
    /**
     * The files the boundary guards read; the boundary tests and resources/boost/ name forbidden namespaces on purpose.
     *
     * @internal
     *
     * @return Generator<int, SplFileInfo>
     */
    function noerdModuleSourceFiles(string $moduleDir): Generator
    {
        foreach (['src', 'resources', 'routes', 'database', 'config', 'app-configs', 'tests'] as $dir) {
            $path = $moduleDir . '/' . $dir;
            if (! is_dir($path)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! in_array($file->getExtension(), ['php', 'yml', 'yaml', 'json', 'stub'], true)) {
                    continue;
                }
                if (str_contains($file->getFilename(), 'ModuleBoundaryTest')) {
                    continue;
                }
                if (str_contains(str_replace('\\', '/', $file->getPathname()), '/resources/boost/')) {
                    continue;
                }

                yield $file;
            }
        }
    }
}

if (! function_exists('noerdSiblingModulePackages')) {
    /**
     * The root namespace => package name of every sibling module, read from their composer.json files.
     *
     * @internal
     *
     * @return array<string, string>
     */
    function noerdSiblingModulePackages(string $moduleDir): array
    {
        $claims = [];
        $requires = [];

        foreach (glob(dirname($moduleDir) . '/*/composer.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true) ?? [];
            $name = (string) ($data['name'] ?? '');
            $requires[$name] = array_keys($data['require'] ?? []);

            foreach (array_keys($data['autoload']['psr-4'] ?? []) as $prefix) {
                $root = implode('\\', array_slice(explode('\\', mb_trim($prefix, '\\')), 0, 2)) . '\\';
                $claims[$root][] = $name;
            }
        }

        // A shared namespace belongs to the package that requires none of the others.
        $prefixes = [];
        foreach ($claims as $root => $packages) {
            $packages = array_values(array_unique($packages));
            $base = array_values(array_filter(
                $packages,
                static fn(string $package): bool => array_intersect($requires[$package] ?? [], $packages) === [],
            ));
            $prefixes[$root] = $base[0] ?? $packages[0];
        }

        return array_filter($prefixes, static fn(string $package): bool => $package !== '');
    }
}

if (! function_exists('assertModuleDependenciesDeclared')) {
    /**
     * Assert that every sibling module the module references is declared in its composer.json.
     *
     * @param  array<int, string>  $allowedPackages
     */
    function assertModuleDependenciesDeclared(string $moduleDir, array $allowedPackages = []): void
    {
        $composer = json_decode((string) file_get_contents($moduleDir . '/composer.json'), true) ?? [];
        $declared = array_merge(
            array_keys($composer['require'] ?? []),
            array_keys($composer['require-dev'] ?? []),
            $allowedPackages,
            [$composer['name'] ?? ''],
        );

        $violations = [];
        foreach (noerdModuleSourceFiles($moduleDir) as $file) {
            $content = (string) file_get_contents($file->getPathname());

            foreach (noerdSiblingModulePackages($moduleDir) as $prefix => $package) {
                if (in_array($package, $declared, true)) {
                    continue;
                }
                if (str_contains($content, $prefix) || str_contains($content, str_replace('\\', '\\\\', $prefix))) {
                    $violations[$package][] = mb_substr($file->getPathname(), mb_strlen($moduleDir) + 1);
                }
            }
        }

        Assert::assertSame(
            [],
            $violations,
            'Undeclared module dependencies found — add them to composer.json (require or require-dev) or remove the usage: '
            . json_encode(array_map(fn(array $files) => array_values(array_unique($files)), $violations), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }
}

if (! function_exists('assertModuleDoesNotReference')) {
    /**
     * Assert that the module neither references nor requires the forbidden namespaces or packages.
     *
     * @param  array<int, string>  $forbidden
     */
    function assertModuleDoesNotReference(string $moduleDir, array $forbidden): void
    {
        $composer = json_decode((string) file_get_contents($moduleDir . '/composer.json'), true) ?? [];
        $required = array_merge(array_keys($composer['require'] ?? []), array_keys($composer['require-dev'] ?? []));

        $packages = array_values(array_filter($forbidden, static fn(string $entry): bool => str_contains($entry, '/')));
        $namespaces = array_map(
            static fn(string $entry): string => mb_rtrim($entry, '\\') . '\\',
            array_values(array_filter($forbidden, static fn(string $entry): bool => ! str_contains($entry, '/'))),
        );

        foreach (noerdSiblingModulePackages($moduleDir) as $prefix => $package) {
            foreach ($namespaces as $namespace) {
                if (str_starts_with($prefix, $namespace)) {
                    $packages[] = $package;
                }
            }
        }

        $violations = [];
        foreach (array_unique($packages) as $package) {
            if (in_array($package, $required, true)) {
                $violations[] = 'composer.json requires ' . $package;
            }
        }

        foreach (noerdModuleSourceFiles($moduleDir) as $file) {
            $content = (string) file_get_contents($file->getPathname());

            foreach ($namespaces as $namespace) {
                if (str_contains($content, $namespace) || str_contains($content, str_replace('\\', '\\\\', $namespace))) {
                    $violations[] = mb_substr($file->getPathname(), mb_strlen($moduleDir) + 1) . ' references ' . $namespace;
                }
            }
        }

        Assert::assertSame(
            [],
            $violations,
            'The module crosses a boundary it must never cross: ' . json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }
}

if (! function_exists('assertModuleBoundary')) {
    /**
     * Run the boundary checks a module's composer.json names under extra.noerd.boundary.
     */
    function assertModuleBoundary(string $moduleDir): void
    {
        $composer = json_decode((string) file_get_contents($moduleDir . '/composer.json'), true) ?? [];
        $boundary = $composer['extra']['noerd']['boundary'] ?? [];

        $forbidden = array_values($boundary['forbidden'] ?? []);
        if ($forbidden !== []) {
            assertModuleDoesNotReference($moduleDir, $forbidden);
        }

        $allowed = $boundary['allowed'] ?? [];
        $allowed = array_is_list($allowed) ? $allowed : array_keys($allowed);

        assertModuleDependenciesDeclared($moduleDir, array_map('strval', $allowed));

        if (is_dir($moduleDir . '/src')) {
            assertCustomPagesUseGateway($moduleDir . '/src');
        }

        assertHelpersAreStatic($moduleDir . '/src/Helpers');
        assertServicesAreNamedService($moduleDir . '/src/Services');
    }
}

if (! function_exists('assertServicesAreNamedService')) {
    /**
     * Assert that every class in the folder is named {Name}Service.
     */
    function assertServicesAreNamedService(string $directory): void
    {
        $files = is_dir($directory)
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : [];
        $violations = [];

        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && ! str_ends_with($file->getBasename('.php'), 'Service')) {
                $violations[] = $file->getFilename();
            }
        }

        sort($violations);

        Assert::assertSame(
            [],
            $violations,
            'A class in src/Services is named {Name}Service — rename it or move it to the folder of its kind: ' . json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }
}

if (! function_exists('assertHelpersAreStatic')) {
    /**
     * Assert that the classes in the folder have static members only.
     */
    function assertHelpersAreStatic(string $directory): void
    {
        $violations = [];
        $files = is_dir($directory)
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : [];

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $depth = 0;
            $statement = '';

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                $text = is_array($token) ? $token[1] : $token;

                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                if ($depth === 1 && in_array($text, ['{', ';'], true)) {
                    $member = mb_trim((string) preg_replace('/\\s+/', ' ', $statement));
                    $isMethod = preg_match('/\\bfunction &? ?(\\w+)/', $member, $method) === 1;
                    $isProperty = ! $isMethod && preg_match('/^(?:(?:public|protected|private|readonly|var)\\b.*)\\$\\w+/', $member) === 1;
                    $isStatic = preg_match('/^[^($]*\\bstatic\\b/', $member) === 1;
                    $isClosedConstructor = $isMethod && $method[1] === '__construct' && str_contains($member, 'private ');

                    if (($isMethod || $isProperty) && ! $isStatic && ! $isClosedConstructor) {
                        $violations[] = $file->getFilename() . ': ' . $member;
                    }
                }

                if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                    $statement = '';
                } elseif ($text === '}') {
                    $depth--;
                    $statement = '';
                } elseif ($text === ';') {
                    $statement = '';
                } else {
                    $statement .= $text;
                }
            }
        }

        Assert::assertSame(
            [],
            $violations,
            'A class in src/Helpers is static only — move it to src/Services or src/Data: ' . json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }
}

if (! function_exists('assertCustomPagesUseGateway')) {
    /**
     * Assert that custom pages make no Eloquent call, model write or DB query of their own.
     */
    function assertCustomPagesUseGateway(string $directory): void
    {
        $eloquent = 'query|create|forceCreate|find|findOrFail|findMany|findOr|first|firstOrFail|firstWhere|firstOrCreate|firstOrNew'
            . '|updateOrCreate|upsert|insert|insertGetId|where\\w*|all|get|destroy|truncate|withoutGlobalScopes?|withTrashed|onlyTrashed'
            . '|with|count|max|min|sum|pluck|orderBy|latest|oldest|select|ofTenant|acrossTenants';
        $violations = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (! str_contains($source, 'CustomPage')) {
                continue;
            }

            $code = '';
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                    $code .= str_repeat("\n", mb_substr_count($token[1], "\n"));

                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            $namespace = preg_match('/^namespace\s+([\w\\\\]+);/m', $code, $match) === 1 ? $match[1] : '';
            $imports = [];
            preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?;/m', $code, $uses, PREG_SET_ORDER);
            foreach ($uses as $use) {
                $imports[$use[2] ?? class_basename($use[1])] = $use[1];
            }

            $resolve = function (string $name) use ($namespace, $imports): string {
                if (str_starts_with($name, '\\')) {
                    return mb_ltrim($name, '\\');
                }

                [$head, $tail] = array_pad(explode('\\', $name, 2), 2, null);

                if (isset($imports[$head])) {
                    return $imports[$head] . ($tail === null ? '' : '\\' . $tail);
                }

                return $namespace === '' ? $name : $namespace . '\\' . $name;
            };

            if (preg_match('/\bclass\s+\w+\s+extends\s+([\w\\\\]+)/', $code, $match) !== 1) {
                continue;
            }

            $parent = $resolve($match[1]);

            if (! class_exists($parent) || ! is_a($parent, \Noerd\CustomPages\CustomPage::class, true)) {
                continue;
            }

            $relative = mb_ltrim(mb_substr($file->getPathname(), mb_strlen($directory)), '/');
            $line = fn(int $offset): int => mb_substr_count(mb_strcut($code, 0, $offset), "\n") + 1;

            preg_match_all('/(?<![\w\\\\$>:])(\\\\?[A-Z][\w\\\\]*)::(' . $eloquent . ')\s*\(/', $code, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($calls as $call) {
                $class = $resolve($call[1][0]);

                if (class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                    $violations[] = "{$relative}:{$line($call[0][1])} {$call[1][0]}::{$call[2][0]}()";
                }
            }

            preg_match_all('/->\s*(save|saveQuietly|saveMany|delete|deleteQuietly|forceDelete|push|updateQuietly|increment|decrement|incrementQuietly|decrementQuietly|incrementEach|decrementEach|forceFill|forceCreate|createQuietly|createMany|touch|attach|detach|sync|syncWithoutDetaching|toggle|updateExistingPivot)\s*\(/', $code, $writes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($writes as $write) {
                $violations[] = "{$relative}:{$line($write[0][1])} ->{$write[1][0]}()";
            }

            // A record of the resource answers update() as well, so only a parameter of the method typed as a model counts.
            preg_match_all('/\bfunction\b[^(]*\(([^)]*)\)[^{;]*\{/', $code, $functions, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($functions as $function) {
                $models = [];
                preg_match_all('/([\\\\\w]+)\s+&?\$(\w+)/', $function[1][0], $parameters, PREG_SET_ORDER);
                foreach ($parameters as $parameter) {
                    $class = $resolve($parameter[1]);

                    if (class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                        $models[] = $parameter[2];
                    }
                }

                if ($models === []) {
                    continue;
                }

                $start = $function[0][1] + mb_strlen($function[0][0], '8bit');
                $depth = 1;
                $end = $start;
                while ($depth > 0 && isset($code[$end])) {
                    $depth += match ($code[$end]) {
                        '{' => 1,
                        '}' => -1,
                        default => 0,
                    };
                    $end++;
                }

                preg_match_all('/\$(' . implode('|', array_unique($models)) . ')\s*->\s*(update|fill)\s*\(/', mb_strcut($code, $start, $end - $start), $updates, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($updates as $update) {
                    $violations[] = "{$relative}:{$line($start + $update[0][1])} \${$update[1][0]}->{$update[2][0]}()";
                }
            }

            preg_match_all('/\$(?!this\b)\w+\s*->\s*(\w+)\s*\(\s*\)\s*->\s*(create|update|firstOrCreate|updateOrCreate|upsert|insert)\s*\(/', $code, $relationWrites, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($relationWrites as $relationWrite) {
                $violations[] = "{$relative}:{$line($relationWrite[0][1])} ->{$relationWrite[1][0]}()->{$relationWrite[2][0]}()";
            }

            preg_match_all('/(?<![\w\\\\$>:])(\\\\?[A-Z][\w\\\\]*)::\w+\s*\(/', $code, $facades, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($facades as $facade) {
                if ($resolve($facade[1][0]) === \Illuminate\Support\Facades\DB::class) {
                    $violations[] = "{$relative}:{$line($facade[0][1])} DB::…()";
                }
            }
        }

        Assert::assertSame(
            [],
            $violations,
            "A custom page reads and writes records only through a resource or a service of its module:\n  " . implode("\n  ", $violations),
        );
    }
}

if (! function_exists('assertModuleUpdateCommandPublishesConfigs')) {
    /**
     * Assert that the update command publishes every shipped YAML and --force restores a changed copy.
     *
     * Runs against a throwaway base path, so parallel workers never read a half-written host config.
     */
    function assertModuleUpdateCommandPublishesConfigs(string $command, string $moduleDir, string $moduleKey): void
    {
        $source = $moduleDir . '/app-configs/' . $moduleKey;

        Assert::assertDirectoryExists($source, "Module ships no app-configs/{$moduleKey} directory.");

        $app = app();
        $originalBasePath = $app->basePath();
        // Resolved before the base path moves: storage_path() follows it.
        $host = storage_path('framework/testing/zz-update-cmd-' . $moduleKey . '-' . getmypid());

        \Illuminate\Support\Facades\File::deleteDirectory($host);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($host . '/config');
        \Illuminate\Support\Facades\File::put($host . '/config/noerd.php', "<?php\n\nreturn [];\n");

        $app->setBasePath($host);

        try {
            $target = $host . '/app-configs/' . $moduleKey;

            $exit = \Illuminate\Support\Facades\Artisan::call($command, ['--no-interaction' => true]);
            Assert::assertSame(0, $exit, "{$command} did not exit cleanly: " . \Illuminate\Support\Facades\Artisan::output());

            $published = null;
            $shipped = array_merge(
                glob($source . '/*/*.yml') ?: [],
                glob($source . '/*/*/*.yml') ?: [],
                array_filter([is_file($source . '/navigation.yml') ? $source . '/navigation.yml' : null]),
            );
            foreach ($shipped as $file) {
                $relative = mb_substr($file, mb_strlen($source) + 1);

                Assert::assertFileExists($target . '/' . $relative, "update did not publish {$relative}");

                $published ??= $target . '/' . $relative;
            }

            Assert::assertNotNull($published, 'module ships no yml files to publish');

            file_put_contents($published, "title: Zz Local Change\n");
            $exit = \Illuminate\Support\Facades\Artisan::call($command, ['--force' => true, '--no-interaction' => true]);
            Assert::assertSame(0, $exit, "{$command} --force did not exit cleanly");
            Assert::assertStringNotContainsString('Zz Local Change', (string) file_get_contents($published));
        } finally {
            $app->setBasePath($originalBasePath);
            \Illuminate\Support\Facades\File::deleteDirectory($host);
        }
    }
}

if (! function_exists('zzNormalizeSpaces')) {
    /**
     * Collapse ICU's U+00A0 and U+202F spaces into plain ones.
     */
    function zzNormalizeSpaces(string $value): string
    {
        return (string) preg_replace('/[\s\x{00a0}\x{202f}]+/u', ' ', $value);
    }
}

if (! function_exists('addTenantLanguage')) {
    /**
     * Switch a further language on for a tenant, which starts in English only.
     */
    function addTenantLanguage(int $tenantId, string $code = 'de'): \Noerd\Models\NoerdLanguage
    {
        return \Noerd\Services\TenantContextService::run($tenantId, fn(): \Noerd\Models\NoerdLanguage => \Noerd\Models\NoerdLanguage::query()->firstOrCreate(
            ['code' => $code],
            ['name' => \Noerd\Helpers\AdminLanguages::nativeName($code), 'is_active' => true, 'is_default' => false, 'sort_order' => 1],
        ));
    }
}

if (! function_exists('assertTranslationsComplete')) {
    /**
     * Assert that every language of a package translates the keys of its de.json and keeps their placeholders.
     *
     * @param  list<string>  $languages
     */
    function assertTranslationsComplete(string $moduleDir, array $languages = ['es', 'fr']): void
    {
        $read = fn(string $code): array => json_decode((string) file_get_contents("{$moduleDir}/resources/lang/{$code}.json"), true, flags: JSON_THROW_ON_ERROR);
        $placeholders = function (string $text): array {
            preg_match_all('/:[A-Za-z_]+/', $text, $matches);
            $names = array_values(array_unique($matches[0]));
            sort($names);

            return $names;
        };
        $keys = array_keys($read('de'));

        foreach ($languages as $code) {
            $translations = $read($code);

            Assert::assertSame([], array_values(array_diff($keys, array_keys($translations))), "{$code}.json lacks texts of de.json");
            Assert::assertSame([], array_values(array_diff(array_keys($translations), $keys)), "{$code}.json translates texts de.json does not know");

            foreach ($translations as $key => $text) {
                Assert::assertSame($placeholders((string) $key), $placeholders((string) $text), "{$code}.json changes the placeholders of \"{$key}\"");
            }
        }
    }
}
