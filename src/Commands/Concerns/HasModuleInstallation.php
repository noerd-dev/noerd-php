<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use function Laravel\Prompts\callout;

use Laravel\Prompts\Elements\Link;
use Laravel\Prompts\Elements\NumberedList;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\TenantAppMigration;
use Noerd\Helpers\TenantSelection;
use Noerd\Models\NoerdApp;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Install and update a module that is a tenant app: publish its configs, register the app and assign it to tenants.
 */
trait HasModuleInstallation
{
    use AsksForTenants;
    use InstallsNoerdModule {
        installOptions as protected sharedInstallOptions;
    }

    /** @var array{created_dirs: int, copied_files: int, skipped_files: int, overwritten_files: int} */
    private array $installResults = [
        'created_dirs' => 0,
        'copied_files' => 0,
        'skipped_files' => 0,
        'overwritten_files' => 0,
    ];

    private ?string $installedAppKey = null;

    private ?string $appTitle = null;

    /**
     * Get the module key in kebab-case, e.g. "business-hours".
     */
    abstract protected function getModuleKey(): string;

    /**
     * Get the app icon: `lucide:{name}` or an icon the module registers.
     */
    abstract protected function getAppIcon(): string;

    abstract protected function getAppRoute(): string;

    abstract protected function getSourceDir(): string;

    /**
     * The title the tenant app starts with.
     */
    protected function getDefaultAppTitle(): string
    {
        return $this->getModuleName();
    }

    /**
     * Modules installed first as dependencies, as tenant-app key => install command.
     *
     * @return array<string, string>
     */
    protected function getRequiredModules(): array
    {
        return [];
    }

    /**
     * Tenant apps assigned along with this one; never removed again by down().
     *
     * @return array<string>
     */
    protected function getRequiredAppKeys(): array
    {
        return array_keys($this->getRequiredModules());
    }

    /**
     * Required apps that only back this app's pages and are attached hidden.
     *
     * @return array<string>
     */
    protected function getHiddenRequiredAppKeys(): array
    {
        return [];
    }

    protected function runInstallation(): int
    {
        return $this->runModuleInstallation();
    }

    protected function runUpdate(): int
    {
        return $this->runModuleUpdate();
    }

    /**
     * @return array<string, string>
     */
    protected function installOptions(): array
    {
        return [
            ...$this->sharedInstallOptions(),
            'build' => 'Run npm build without asking (required to build in non-interactive runs)',
            'scaffold' => 'Silent post-scaffold run (noerd:make-app) — only the tenants that get the app are asked',
            'reset-navigation' => 'Replace the app navigation with the module template (an update keeps it otherwise)',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function installValueOptions(): array
    {
        return [
            'tenant' => 'Write the migration that assigns the app without asking — a tenant id, a name or "all" (repeatable; required in non-interactive runs)',
        ];
    }

    protected function getModuleRoot(): string
    {
        return dirname($this->getSourceDir(), 2);
    }

    /**
     * Republish the YAML configs, then run the module's idempotent setup steps.
     */
    protected function runModuleUpdate(): int
    {
        if (! $this->ensureNoerdInstalled()) {
            return Command::FAILURE;
        }

        // An app registered without its published folder diverts here: create the folder instead of failing.
        $targetDir = $this->prepareTargetDir();

        if ($targetDir === null) {
            return Command::FAILURE;
        }

        $this->info("Updating {$this->getModuleName()} configurations...");
        $this->line('');

        try {
            $this->publishAppConfigs($targetDir);

            $this->publishUpdateNavigation($targetDir);

            $this->ensureRegistrationMigration();
            $this->publishModuleResources(update: true);
            $this->displayPublishSummary($this->installResults);
            $this->ensureModuleSetup();

            $this->line('');
            $this->info("{$this->getModuleName()} configurations updated!");

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Error updating {$this->getModuleName()}: " . $e->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * Run a step without output. Prompts must not fire inside: they would wait invisibly.
     */
    protected function silently(callable $step): mixed
    {
        $verbosity = $this->output->getVerbosity();
        $this->output->setVerbosity(OutputInterface::VERBOSITY_QUIET);

        try {
            return $step();
        } finally {
            $this->output->setVerbosity($verbosity);
        }
    }

    protected function runModuleInstallation(): int
    {
        if (! $this->ensureNoerdInstalled()) {
            return Command::FAILURE;
        }

        if ($this->isScaffoldInstall()) {
            return $this->runScaffoldInstallation();
        }

        $this->installRequiredModules();

        // Run as update when installed, so no duplicate app row is written and the navigation stays.
        $appKey = $this->deriveAppKey($this->getModuleKey());
        if ($this->tenantAppRegistered($appKey)) {
            $this->info("{$this->getModuleName()} is already installed. Running update instead...");
            $this->line('');

            $updateResult = $this->runModuleUpdate();

            // Offer the tenant assignment on the update path too.
            if ($updateResult === Command::SUCCESS) {
                if ($this->promptAppTenantAssignment($appKey) !== null) {
                    $this->askForMigration();
                }

                $this->displayModuleReady();
            }

            return $updateResult;
        }

        $this->info("Installing {$this->getModuleName()}...");
        $this->line('');

        $this->appTitle = ModuleInstallContext::isDependencyInstall()
            ? $this->getDefaultAppTitle()
            : $this->ask('App title', $this->getDefaultAppTitle());

        $targetDir = $this->prepareTargetDir();

        if ($targetDir === null) {
            return Command::FAILURE;
        }

        try {
            $this->publishAppConfigs($targetDir);
            $this->installAsNewApp($this->getSourceDir(), $targetDir);
            $this->publishModuleResources(update: false);
            $this->displayPublishSummary($this->installResults);

            $this->line('');
            $this->info("{$this->getModuleName()} successfully installed!");

            if ($this->installedAppKey) {
                $this->promptAppTenantAssignment($this->installedAppKey);
            }

            $this->askForMigration();
            $this->ensureModuleSetup();
            $this->askForNpmBuild();

            if ($this->npmFailed) {
                $this->error("{$this->getModuleName()} is installed, but the frontend is not built. Fix the npm error above and run: npm install && npm run build");

                return Command::FAILURE;
            }

            $this->displayModuleReady();

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Error installing {$this->getModuleName()}: " . $e->getMessage());
            $this->warnAboutDeferredNpm();

            return Command::FAILURE;
        }
    }

    /**
     * Restores a row deleted after its migration already ran, without a duplicate.
     */
    protected function ensureTenantAppRegistered(string $appKey): void
    {
        NoerdApp::firstOrCreate(
            ['name' => $appKey],
            [
                'title' => $this->appTitle ?? $this->getDefaultAppTitle(),
                'icon' => $this->getAppIcon(),
                'route' => $this->getAppRoute(),
                'is_active' => true,
            ],
        );

        $this->installedAppKey = $appKey;
    }

    protected function getMigrationStubPath(): string
    {
        return dirname($this->getSourceDir()) . '/stubs/add_' . $this->getModuleKey() . '_tenant_app.php.stub';
    }

    /**
     * Reuses an existing registration migration of the app; returns its filename.
     */
    protected function publishMigration(): ?string
    {
        $stubPath = $this->getMigrationStubPath();

        if (! file_exists($stubPath)) {
            $this->warn("Migration stub not found: {$stubPath}");

            return null;
        }

        $existingMigrations = glob(TenantAppMigration::pattern($this->getModuleKey()));
        if (! empty($existingMigrations)) {
            return basename($existingMigrations[0]);
        }

        $filename = TenantAppMigration::write(
            $stubPath,
            $this->getModuleKey(),
            $this->deriveAppKey($this->getModuleKey()),
            $this->appTitle ?? $this->getDefaultAppTitle(),
            $this->getAppIcon(),
            $this->getAppRoute(),
        );

        $this->line("<info>✓ Migration published:</info> database/migrations/{$filename}");

        return $filename;
    }

    /**
     * Run another module's install command as a dependency that asks nothing.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function installDependencyModule(string $command, array $arguments = []): int
    {
        return (int) ModuleInstallContext::asDependency(
            fn(): int => Artisan::call($command, $arguments, $this->output),
        );
    }

    /**
     * The navigation belongs to the host once published: copy it only when missing or with --reset-navigation.
     */
    private function publishUpdateNavigation(string $targetDir): void
    {
        $navSource = $this->getSourceDir() . DIRECTORY_SEPARATOR . 'navigation.yml';
        $navTarget = $targetDir . DIRECTORY_SEPARATOR . 'navigation.yml';

        if (! file_exists($navSource)) {
            return;
        }

        if (file_exists($navTarget) && ! $this->option('reset-navigation')) {
            $this->installResults['skipped_files']++;
            $this->line("<comment>Kept:</comment> {$this->getModuleKey()}/navigation.yml (replace it with --reset-navigation)");

            return;
        }

        $existed = file_exists($navTarget);

        if (! copy($navSource, $navTarget)) {
            throw new Exception("Failed to copy file: {$navSource} to {$navTarget}");
        }

        $this->installResults[$existed ? 'overwritten_files' : 'copied_files']++;
        $this->line(($existed ? '<comment>Replaced:</comment> ' : '<info>Copying:</info> ') . "{$this->getModuleKey()}/navigation.yml");
    }

    /**
     * The silent run after noerd:make-app: only the tenant assignment is asked.
     */
    private function isScaffoldInstall(): bool
    {
        return (bool) $this->option('scaffold');
    }

    /**
     * Publish, register and run the assigning migration at once; existing files are overwritten without asking.
     */
    private function runScaffoldInstallation(): int
    {
        $appKey = $this->deriveAppKey($this->getModuleKey());

        $this->input->setOption('force', true);

        $this->appTitle = $this->getDefaultAppTitle();
        $targetDir = $this->prepareTargetDir(quiet: true);

        if ($targetDir === null) {
            return Command::FAILURE;
        }

        try {
            $this->silently(function () use ($targetDir, $appKey): void {
                $this->publishAppConfigs($targetDir);

                if (NoerdApp::where('name', $appKey)->exists()) {
                    $this->ensureTenantAppRegistered($appKey);
                } else {
                    $this->installAsNewApp($this->getSourceDir(), $targetDir);
                }

                $this->publishModuleResources(update: true);
            });
        } catch (Throwable $e) {
            $this->error("Error installing {$this->getModuleName()}: " . $e->getMessage());

            return Command::FAILURE;
        }

        $given = $this->optionNames('tenant');
        $tenants = match (true) {
            $given !== [] => $this->portableTenants($given),
            $this->input->isInteractive() => $this->askTenantSelection($appKey),
            default => TenantSelection::ALL,
        };
        $filename = $tenants === null ? null : $this->writeAssignmentMigration($appKey, $tenants);

        if ($filename !== null) {
            $this->runWrittenMigration($filename);
        }

        return Command::SUCCESS;
    }

    /**
     * A failing dependency is reported, never fatal.
     */
    private function installRequiredModules(): void
    {
        foreach ($this->getRequiredModules() as $appKey => $command) {
            if ($this->tenantAppRegistered(mb_strtoupper($appKey))) {
                continue;
            }

            $this->line('');
            $this->info("{$this->getModuleName()} requires " . mb_strtoupper($appKey) . ", running {$command}...");

            try {
                $arguments = $this->option('force') ? ['--force' => true] : [];

                if ($this->installDependencyModule($command, $arguments) !== Command::SUCCESS) {
                    $this->warn("{$command} did not complete.");
                }
            } catch (Throwable $e) {
                $this->warn("Failed to run {$command}: " . $e->getMessage());
            }
        }
    }

    /**
     * Offer the migration that assigns the app to tenants, unless installed as a dependency.
     */
    private function promptAppTenantAssignment(string $appKey): ?string
    {
        if (ModuleInstallContext::isDependencyInstall()) {
            $this->line('');
            $this->comment("Tenant assignment for '{$this->getModuleName()}' follows the app that requires it.");

            return null;
        }

        $this->line('');

        $given = $this->optionNames('tenant');

        if ($given !== []) {
            $tenants = $this->portableTenants($given);

            return $tenants === null ? null : $this->writeAssignmentMigration($appKey, $tenants);
        }

        // Without a person to ask nothing is written: a deploy must never hand an app to every tenant by a prompt default.
        if (! $this->input->isInteractive()) {
            $this->comment("Non-interactive run: no migration assigns '{$this->getModuleName()}' to tenants.");
            $this->comment('Write it with --tenant=all (or --tenant="Site A") or afterwards with:');
            $this->line('  php artisan noerd:assign-apps-to-tenant --tenant=all --apps=' . $appKey . ' --migration');

            return null;
        }

        if (! $this->confirm('Would you like to write a migration that assigns the app to tenants?', true)) {
            $this->comment('Assign it later with: php artisan noerd:assign-apps-to-tenant --apps=' . $appKey . ' [--migration]');

            return null;
        }

        return $this->writeAssignmentMigration($appKey, $this->askTenantSelection($appKey));
    }

    /**
     * Write the migration that assigns the app and its required apps; null when there is nobody to assign to.
     *
     * @param  string|list<string>  $tenants
     */
    private function writeAssignmentMigration(string $appKey, string|array $tenants): ?string
    {
        if ($tenants === []) {
            $this->comment("No tenant was chosen — no migration assigns '{$appKey}'.");

            return null;
        }

        $required = $this->requiredAppKeysFor($appKey);
        $hiddenKeys = array_map(strtoupper(...), $this->getHiddenRequiredAppKeys());
        $visibleRequired = array_values(array_diff($required, $hiddenKeys));
        $hiddenRequired = array_values(array_intersect($required, $hiddenKeys));

        $filename = ProvisioningMigration::writeAppAssignments(array_values(array_filter([
            ['action' => 'assign', 'apps' => [$appKey], 'tenants' => $tenants],
            $visibleRequired !== [] ? ['action' => 'assign', 'apps' => $visibleRequired, 'tenants' => $tenants, 'keep' => true] : null,
            $hiddenRequired !== [] ? ['action' => 'assign', 'apps' => $hiddenRequired, 'tenants' => $tenants, 'hidden' => true, 'keep' => true] : null,
        ])), 'php artisan ' . $this->getName());

        $this->line("<info>✓ Migration written:</info> database/migrations/{$filename} — the next migrate assigns '{$appKey}'; commit it for every other system");

        return $filename;
    }

    /**
     * A required app whose package is not installed here is skipped, not fatal.
     *
     * @return array<string>
     */
    private function requiredAppKeysFor(string $appKey): array
    {
        $keys = array_values(array_unique(array_filter(
            array_map(strtoupper(...), $this->getRequiredAppKeys()),
            static fn(string $key): bool => $key !== $appKey,
        )));

        if ($keys === []) {
            return [];
        }

        $registered = NoerdApp::whereIn('name', $keys)->pluck('name')->all();

        foreach (array_diff($keys, $registered) as $missing) {
            $this->warn("Required app '{$missing}' is not installed — assign it with noerd:assign-apps-to-tenant once its module is installed.");
        }

        return array_values(array_intersect($keys, $registered));
    }

    /**
     * Skipped for a dependency: the app the user asked for closes the run.
     */
    private function displayModuleReady(): void
    {
        if (ModuleInstallContext::isDependencyInstall()) {
            return;
        }

        callout("{$this->getModuleName()} is ready", [
            'You can start your local development using:',
            new NumberedList([
                'Run: php artisan dev',
                'Open: ' . new Link($this->appReadyUrl()) . ' and log in with your admin user',
            ]),
            'New to noerd? Check out the ' . new Link('https://noerd.dev', 'documentation') . '.',
            'Now go build an amazing business app!',
        ]);
    }

    /**
     * Falls back to the apps page when the app route is missing or needs parameters.
     */
    private function appReadyUrl(): string
    {
        $appsUrl = mb_rtrim((string) config('app.url'), '/') . '/' . RoutePrefix::path('apps');
        $route = $this->getAppRoute();

        if (! Route::has($route)) {
            return $appsUrl;
        }

        try {
            return route($route);
        } catch (Throwable) {
            return $appsUrl;
        }
    }

    private function installAsNewApp(string $sourceDir, string $targetDir): void
    {
        // Copy the navigation before the registration, which may abort early.
        $navSource = $sourceDir . DIRECTORY_SEPARATOR . 'navigation.yml';
        $navTarget = $targetDir . DIRECTORY_SEPARATOR . 'navigation.yml';

        if (file_exists($navSource)) {
            copy($navSource, $navTarget);
            $this->line("<info>Copied navigation.yml to:</info> app-configs/{$this->getModuleKey()}/navigation.yml");
            $this->installResults['copied_files']++;
        }

        $appKey = $this->deriveAppKey($this->getModuleKey());

        $this->line("<comment>App key:</comment> {$appKey}");
        $this->line("<comment>App icon:</comment> {$this->getAppIcon()}");
        $this->line("<comment>Main route:</comment> {$this->getAppRoute()}");

        // The migration is published for the next migrate and never run here; the row is written directly.
        $this->publishMigration();
        $this->ensureTenantAppRegistered($appKey);
    }

    /**
     * Publish the registering migration for an app whose row came from elsewhere, so the next system registers it too.
     */
    private function ensureRegistrationMigration(): void
    {
        $stubPath = $this->getMigrationStubPath();
        $pattern = TenantAppMigration::pattern($this->getModuleKey());

        if (! file_exists($stubPath) || ! empty(glob($pattern)) || ! Schema::hasTable('noerd_apps')) {
            return;
        }

        $app = NoerdApp::where('name', $this->deriveAppKey($this->getModuleKey()))->first();

        if (! $app) {
            return;
        }

        $filename = TenantAppMigration::write(
            $stubPath,
            $this->getModuleKey(),
            (string) $app->name,
            (string) $app->title,
            (string) $app->icon,
            (string) $app->route,
        );

        $this->line("<info>✓ Migration published:</info> database/migrations/{$filename} — commit it, so a deployment registers the app");
    }

    /**
     * Derive the tenant-app key: umlauts transliterated, uppercase.
     */
    private function deriveAppKey(string $moduleKey): string
    {
        return mb_strtoupper(Str::ascii($moduleKey, 'de'));
    }

    /**
     * A missing table reads as not registered.
     */
    private function tenantAppRegistered(string $appKey): bool
    {
        return Schema::hasTable('noerd_apps') && NoerdApp::where('name', $appKey)->exists();
    }

    /**
     * Null when the source is missing or the folder cannot be created (already reported).
     */
    private function prepareTargetDir(bool $quiet = false): ?string
    {
        $sourceDir = $this->getSourceDir();

        if (! is_dir($sourceDir)) {
            $this->error("Source directory not found: {$sourceDir}");

            return null;
        }

        $targetDir = AppConfigsPath::absolute($this->getModuleKey());

        if (! is_dir($targetDir)) {
            if (! mkdir($targetDir, 0755, true) && ! is_dir($targetDir)) {
                $this->error("Failed to create target directory: app-configs/{$this->getModuleKey()}/");

                return null;
            }

            if (! $quiet) {
                $this->info("Created target directory: app-configs/{$this->getModuleKey()}/");
            }
        }

        return $targetDir;
    }

    private function publishAppConfigs(string $targetDir): void
    {
        foreach ($this->copyConfigSubdirectories($this->getSourceDir(), $targetDir) as $key => $count) {
            $this->installResults[$key] += $count;
        }
    }
}
