<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Exception;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

use function Laravel\Prompts\text;

use Noerd\Commands\Concerns\AsksForIcon;
use Noerd\Commands\Concerns\AsksForVendor;
use Noerd\Commands\Concerns\PreparesModuleWorkspace;
use Noerd\Commands\Concerns\RequiresNoerdInstallation;
use Noerd\Dashboard\Dashboard;
use Noerd\Helpers\ModulesPath;
use Noerd\Helpers\StubPaths;

final class MakeModuleCommand extends Command
{
    use AsksForIcon;
    use AsksForVendor;
    use PreparesModuleWorkspace;
    use RequiresNoerdInstallation;

    /**
     * Folders the generators fill later.
     */
    private const EMPTY_FOLDERS = [
        'src/Actions',
        'src/CustomPages',
        'src/Dialogs',
        'src/Lookups',
        'src/Models',
        'src/Resources',
        'resources/js/fields',
        'database/migrations',
        'database/factories',
        'database/seeders',
        'tests/Traits',
        'app-configs/{{module-name}}/lists',
        'app-configs/{{module-name}}/details',
    ];

    protected $signature = 'noerd:make-module
        {name? : The name of the module (e.g. inventory)}
        {--vendor= : Vendor of the package and its namespace; left out, the vendor of the project}
        {--title= : The display title of the tenant app}
        {--icon= : The Lucide icon of the tenant app (name or lucide:name)}
        {--no-hints : Do not print the next steps (noerd:make-app runs them itself)}';

    protected $description = 'Create a new Noerd module: package, provider, dashboard, routes, frontend registration, install/update commands';

    private string $vendor;

    private string $moduleName;

    private string $moduleNameStudly;

    private string $appTitle;

    private string $appIcon;

    private string $basePath;

    public function __construct(private readonly Filesystem $filesystem)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! $this->ensureNoerdInstalled()) {
            return self::FAILURE;
        }

        $name = $this->argument('name') ?? text(
            label: 'Module name (e.g. inventory, business-hours)',
            placeholder: 'inventory',
            required: true,
        );

        // An all-uppercase name (SALES) is lowercased, not kebab-split letter by letter.
        $name = mb_trim((string) $name);
        $kebab = preg_match('/[a-z]/', $name) === 1 ? Str::kebab($name) : mb_strtolower($name);
        $this->moduleName = mb_trim((string) preg_replace('/[\s_-]+/', '-', $kebab), '-');

        if (! preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', $this->moduleName)) {
            $this->error("Invalid module name '{$name}': start with a letter and use letters, digits and hyphens only (e.g. inventory, business-hours, shop2).");

            return self::FAILURE;
        }

        $vendor = $this->resolveVendor(ask: $this->input->isInteractive());

        if ($vendor === null) {
            return self::FAILURE;
        }

        $this->vendor = $vendor;
        $this->moduleNameStudly = Str::studly($this->moduleName);
        $this->basePath = ModulesPath::absolute($this->moduleName);

        $this->appTitle = $this->option('title') ?? text(
            label: 'App Title (display name, e.g. Inventory Management)',
            default: Str::headline($this->moduleName),
            required: true,
        );

        $icon = $this->option('icon');
        if ($icon === null && ! $this->input->isInteractive()) {
            $this->error('The --icon option is required when running non-interactively.');

            return self::FAILURE;
        }
        $this->appIcon = $this->normalizeIcon($icon ?? $this->askForIcon());

        $this->info("Creating Noerd module: {$this->package()}");
        $this->info("App title: {$this->appTitle} (icon {$this->appIcon})");
        $this->line('');

        if ($this->filesystem->isDirectory($this->basePath)) {
            $this->error("Module directory already exists: {$this->basePath}");

            return self::FAILURE;
        }

        try {
            $this->writeFiles();
            $this->prepareModuleWorkspace();
            $this->updateMainComposerJson();

            $this->line('');
            $this->info('Module successfully created!');

            if ($this->option('no-hints')) {
                return self::SUCCESS;
            }

            $this->line('');
            $this->warn('Next steps:');
            $this->line("  1. composer update {$this->package()}");
            $this->line("  2. php artisan noerd:install-{$this->moduleName}");
            $this->line("  3. Create a model + migration in the module, then php artisan noerd:make-resource {Model} --app={$this->moduleName}");
            $this->line('  4. npm run build — the host loads resources/js/noerd-module.ts of the module');
            $this->line("  5. With Laravel Boost installed, noerd:install-{$this->moduleName} registers the module guideline in boost.json for AI agents");

            return self::SUCCESS;
        } catch (Exception $e) {
            $this->error('Error creating module: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    private function package(): string
    {
        return "{$this->vendor}/{$this->moduleName}";
    }

    private function moduleNamespace(): string
    {
        return self::vendorNamespace($this->vendor) . '\\' . $this->moduleNameStudly;
    }

    private function writeFiles(): void
    {
        $replacements = $this->replacements();
        $dashboard = MakeDashboardCommand::dashboardClassFor($this->moduleName);
        $dashboardYaml = MakeDashboardCommand::yamlNameFor($this->moduleName);

        $files = [
            'composer.json' => 'module/composer.stub',
            "src/Providers/{$this->moduleNameStudly}ServiceProvider.php" => 'module/service-provider.stub',
            "src/Commands/{$this->moduleNameStudly}InstallCommand.php" => 'module/install-command.stub',
            "src/Commands/{$this->moduleNameStudly}UpdateCommand.php" => 'module/update-command.stub',
            "src/Dashboards/{$dashboard}.php" => 'resource/dashboard.stub',
            "resources/js/pages/{$dashboard}.tsx" => 'resource/pages/dashboard.stub',
            'resources/js/noerd-module.ts' => 'module/noerd-module.stub',
            "routes/{$this->moduleName}-routes.php" => 'module/routes.stub',
            "app-configs/{$this->moduleName}/dashboards/{$dashboardYaml}.yml" => 'resource/dashboard.yml.stub',
            "app-configs/{$this->moduleName}/navigation.yml" => 'module/navigation.stub',
            // Its `{{APP_*}}` placeholders are filled by the install command.
            "app-configs/stubs/add_{$this->moduleName}_tenant_app.php.stub" => 'module/tenant-app-migration.stub',
            'resources/lang/de.json' => 'module/lang-de.stub',
            'resources/lang/es.json' => 'module/lang-es.stub',
            'resources/lang/fr.json' => 'module/lang-fr.stub',
            'resources/boost/guidelines/core.blade.php' => 'module/boost-guideline.stub',
            'AGENTS.md' => 'module/agents.stub',
            'CLAUDE.md' => 'module/claude.stub',
            'tests/Feature/ModuleBoundaryTest.php' => 'module/module-boundary-test.stub',
            'tests/Feature/TranslationsTest.php' => 'module/translations-test.stub',
        ];

        foreach ($files as $file => $stub) {
            $this->writeFile($file, strtr($this->filesystem->get(StubPaths::resolve($stub)), $replacements));
            $this->line("<info>Created:</info> {$file}");
        }

        foreach (self::EMPTY_FOLDERS as $folder) {
            $this->writeFile(strtr($folder, $replacements) . '/.gitkeep', '');
        }
    }

    private function writeFile(string $file, string $content): void
    {
        $this->filesystem->ensureDirectoryExists(dirname("{$this->basePath}/{$file}"));
        $this->filesystem->put("{$this->basePath}/{$file}", $content);
    }

    /**
     * @return array<string, string>
     */
    private function replacements(): array
    {
        $key = Str::upper($this->moduleName);

        return [
            '{{package}}' => $this->package(),
            '{{ModuleNamespace}}' => $this->moduleNamespace(),
            '{{ModuleNamespaceJson}}' => str_replace('\\', '\\\\', $this->moduleNamespace()),
            '{{module-name}}' => $this->moduleName,
            '{{ModuleName}}' => $this->moduleNameStudly,
            '{{MODULE_KEY}}' => $key,
            '{{table-prefix}}' => str_replace('-', '_', $this->moduleName),
            '{{noerd-constraint}}' => $this->noerdConstraint(),
            '{{AppTitle}}' => str_replace("'", "''", $this->appTitle),
            '{{AppTitlePhp}}' => addcslashes($this->appTitle, "'\\"),
            '{{app-icon}}' => $this->appIcon,
            '{{Namespace}}' => $this->moduleNamespace() . '\\Dashboards',
            '{{Class}}' => MakeDashboardCommand::dashboardClassFor($this->moduleName),
            '{{imports}}' => 'use ' . Dashboard::class . ';',
            '{{access}}' => "apps:\n  - {$key}",
        ];
    }

    private function updateMainComposerJson(): void
    {
        $composerJsonPath = base_path('composer.json');
        // Decoded into objects so an empty `{}` is written back unchanged.
        $definition = json_decode($this->filesystem->get($composerJsonPath), false, 512, JSON_THROW_ON_ERROR);

        $composerName = $this->package();
        $require = (array) ($definition->require ?? []);

        if (isset($require[$composerName])) {
            return;
        }

        // A path repository serves the module as a dev version, which a fresh Laravel project refuses.
        $require[$composerName] = '*@dev';
        $definition->require = (object) $this->sortComposerPackages($require);

        $json = json_encode(
            $definition,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        $this->filesystem->put($composerJsonPath, $json . "\n");
        $this->line("<info>Updated:</info> main composer.json (added {$composerName})");
    }

    /**
     * The caret constraint on the release line the core names as its branch alias.
     */
    private function noerdConstraint(): string
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        return '^' . Str::before($composer['extra']['branch-alias']['dev-main'], '.x-dev');
    }

    /**
     * Order a require block the way Composer does: php, then platform packages, then alphabetically.
     *
     * @param  array<string, string>  $packages
     * @return array<string, string>
     */
    private function sortComposerPackages(array $packages): array
    {
        $prefix = fn(string $requirement): string => (string) preg_replace(
            [
                '/^php$/',
                '/^hhvm-/',
                '/^ext-/',
                '/^lib-/',
                '/^\D/',
                '/^(?!php$|hhvm-|ext-|lib-)/',
            ],
            [
                '0-$0',
                '1-$0',
                '2-$0',
                '3-$0',
                '4-$0',
                '5-$0',
            ],
            $requirement,
        );

        uksort($packages, fn(string $a, string $b): int => strnatcmp($prefix($a), $prefix($b)));

        return $packages;
    }
}
