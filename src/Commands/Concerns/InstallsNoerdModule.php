<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Console\Command;
use Noerd\Helpers\AppConfigFolders;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\ModuleInstallContext;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * The install and update command of every noerd module, with or without a tenant app.
 */
trait InstallsNoerdModule
{
    use PublishesConfigDirectory;
    use PublishesModuleConfig;
    use RegistersBoostPackage;
    use RequiresNoerdInstallation;
    use RestoresPromptMode;
    use RunsNpmBuild;
    use WritesHostAppConfigs;

    public function __construct()
    {
        parent::__construct();

        $this->declareInstallOptions();
    }

    abstract protected function getModuleName(): string;

    public function handle(): int
    {
        return $this->isUpdateCommand() ? $this->runUpdate() : $this->runInstallation();
    }

    protected function runInstallation(): int
    {
        return $this->runSupportModuleInstallation();
    }

    protected function runUpdate(): int
    {
        return $this->runSupportModuleUpdate();
    }

    /**
     * The options every module command understands, added when the signature lacks them.
     *
     * @return array<string, string>
     */
    protected function installOptions(): array
    {
        return [
            'force' => 'Overwrite existing files without asking',
            'migrate' => 'Run migrations without asking (required to migrate in non-interactive runs)',
        ];
    }

    /**
     * The shared options that take values, repeatable and added like installOptions().
     *
     * @return array<string, string>
     */
    protected function installValueOptions(): array
    {
        return [];
    }

    protected function getModuleRoot(): string
    {
        return dirname((string) (new ReflectionClass($this))->getFileName(), 3);
    }

    /**
     * The folder of YAML configs for pages that hang in other apps' navigation.
     */
    protected function getAppConfigsDir(): ?string
    {
        return null;
    }

    /**
     * @return array<string>
     */
    protected function getAdditionalSubdirectories(): array
    {
        return [];
    }

    /**
     * Publish further files (a host config file) before the migration prompt; must be idempotent.
     */
    protected function publishModuleExtras(bool $update): void {}

    /**
     * Run the module's own setup steps after the migration, on install and update; must be idempotent.
     */
    protected function ensureModuleSetup(): void {}

    protected function runSupportModuleInstallation(): int
    {
        if (! $this->ensureNoerdInstalled()) {
            return Command::FAILURE;
        }

        $this->info("Installing {$this->getModuleName()}...");
        $this->line('');

        try {
            $this->publishModuleResources(update: false);

            if (glob($this->getModuleRoot() . '/database/migrations/*.php') !== []) {
                $this->askForMigration();
            }

            $this->ensureModuleSetup();
            $this->finishDeferredNpm();

            if ($this->npmFailed) {
                $this->error("{$this->getModuleName()} is installed, but the frontend is not built. Fix the npm error above and run: npm install && npm run build");

                return Command::FAILURE;
            }
        } catch (Throwable $e) {
            $this->error("Error installing {$this->getModuleName()}: " . $e->getMessage());
            $this->warnAboutDeferredNpm();

            return Command::FAILURE;
        }

        $this->line('');
        $this->info("{$this->getModuleName()} successfully installed!");

        return Command::SUCCESS;
    }

    protected function runSupportModuleUpdate(): int
    {
        if (! $this->ensureNoerdInstalled()) {
            return Command::FAILURE;
        }

        $this->info("Updating {$this->getModuleName()}...");
        $this->line('');

        try {
            $this->publishModuleResources(update: true);
            $this->ensureModuleSetup();
        } catch (Throwable $e) {
            $this->error("Error updating {$this->getModuleName()}: " . $e->getMessage());

            return Command::FAILURE;
        }

        $this->line('');
        $this->info("{$this->getModuleName()} updated!");

        return Command::SUCCESS;
    }

    protected function publishModuleResources(bool $update): void
    {
        $this->publishModuleConfigs($update);

        $appConfigsDir = $this->getAppConfigsDir();
        if ($appConfigsDir !== null && is_dir($appConfigsDir)) {
            $this->copyConfigSubdirectories($appConfigsDir, AppConfigsPath::absolute(basename($appConfigsDir)));
        }

        $this->publishSetupConfigs();
        $this->publishModuleExtras($update);
        $this->registerBoostPackage($this->getModuleRoot());
    }

    /**
     * Copy every standard app-config subdirectory into the project.
     *
     * @return array{created_dirs: int, copied_files: int, skipped_files: int, overwritten_files: int}
     */
    protected function copyConfigSubdirectories(string $sourceDir, string $targetDir): array
    {
        $totals = ['created_dirs' => 0, 'copied_files' => 0, 'skipped_files' => 0, 'overwritten_files' => 0];

        $subdirectories = array_merge(
            ['lists', 'details', 'dialogs', 'settings', 'custom', 'dashboards'],
            $this->getAdditionalSubdirectories(),
        );

        foreach ($subdirectories as $subdir) {
            $source = $sourceDir . DIRECTORY_SEPARATOR . $subdir;

            if (! is_dir($source)) {
                continue;
            }

            $results = $this->publishConfigDirectory($source, $targetDir . DIRECTORY_SEPARATOR . $subdir, AppConfigsPath::absolute());

            foreach ($results as $key => $count) {
                $totals[$key] += $count;
            }
        }

        AppConfigFolders::ensureForApp($targetDir);

        return $totals;
    }

    /**
     * Offer to migrate; a non-interactive run needs --migrate and a dependency install never asks.
     */
    protected function askForMigration(): void
    {
        if (ModuleInstallContext::isDependencyInstall()) {
            return;
        }

        $this->line('');

        $migrate = (bool) $this->option('migrate');

        if (! $migrate && ! $this->input->isInteractive()) {
            $this->line('<comment>Non-interactive run: skipping migrations. Run them with: php artisan migrate</comment>');

            return;
        }

        if (! $migrate) {
            $this->info('It is recommended to run migrations to ensure all database tables are up to date.');

            if (! $this->confirm('Would you like to run php artisan migrate now?', true)) {
                return;
            }
        }

        if ($this->call('migrate', $this->input->isInteractive() ? [] : ['--force' => true]) !== Command::SUCCESS) {
            throw new RuntimeException('php artisan migrate did not complete. Fix the error and run this command again.');
        }
    }

    protected function askForNpmBuild(): void
    {
        if (ModuleInstallContext::isDependencyInstall()) {
            return;
        }

        $this->installDeferredNpmPackages();
        ModuleInstallContext::takeDeferredNpmBuild();

        if ($this->npmFailed) {
            return;
        }

        $this->line('');

        $build = $this->input->hasOption('build') && (bool) $this->option('build');

        if (! $build && ! $this->input->isInteractive()) {
            $this->line('<comment>Non-interactive run: skipping npm build. Run it with: npm run build</comment>');

            return;
        }

        if ($build || $this->confirm('Would you like to run "npm run build" to compile frontend assets?', true)) {
            $this->executeNpmBuild();
        } else {
            $this->line('<comment>Skipping npm build. You can run it manually later with: npm run build</comment>');
        }
    }

    protected function finishDeferredNpm(): void
    {
        if (ModuleInstallContext::isDependencyInstall() || ! ModuleInstallContext::hasDeferredNpm()) {
            return;
        }

        $this->askForNpmBuild();
    }

    /**
     * Warn when a deferred npm setup never ran because the installation failed.
     */
    protected function warnAboutDeferredNpm(): void
    {
        if (ModuleInstallContext::isDependencyInstall() || ! ModuleInstallContext::hasDeferredNpm()) {
            return;
        }

        ModuleInstallContext::takeDeferredNpmPackages();
        ModuleInstallContext::takeDeferredNpmBuild();

        $this->warn('The frontend was not set up. Run it manually once the error is fixed:');
        $this->warn('  npm install && npm run build');
    }

    private function isUpdateCommand(): bool
    {
        return str_starts_with((string) $this->getName(), 'noerd:update');
    }

    /**
     * Runs from the constructor because the options must exist before the input is bound.
     */
    private function declareInstallOptions(): void
    {
        $definition = $this->getDefinition();

        foreach ($this->installOptions() as $name => $description) {
            if (! $definition->hasOption($name)) {
                $definition->addOption(new InputOption($name, null, InputOption::VALUE_NONE, $description));
            }
        }

        foreach ($this->installValueOptions() as $name => $description) {
            if (! $definition->hasOption($name)) {
                $definition->addOption(new InputOption($name, null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, $description));
            }
        }
    }
}
