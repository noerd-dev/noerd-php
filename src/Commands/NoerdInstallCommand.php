<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;

use Laravel\Prompts\Elements\Link;
use Laravel\Prompts\Elements\NumberedList;
use Noerd\Commands\Concerns\PublishesNoerdContent;
use Noerd\Commands\Concerns\SetsUpHostFrontend;
use Noerd\Helpers\EnvExample;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Helpers\ModulesPath;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\Tenancy;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantProvisioningService;

/** @internal */
class NoerdInstallCommand extends Command
{
    use PublishesNoerdContent;
    use SetsUpHostFrontend;

    protected $signature = 'noerd:install
                            {--force : Overwrite existing files without asking}
                            {--migrate : Run migrations without asking (required to migrate in non-interactive runs)}
                            {--build : Run npm build without asking (required to build in non-interactive runs)}
                            {--modules : The project uses modules (asked on a fresh installation; without it you work in the project itself)}';

    protected $description = 'Install noerd: publish the setup app configs, config and assets, then migrate and create the first admin';

    public function handle(): int
    {
        $this->info('Installing noerd content...');

        try {
            $usesModules = $this->askUsesModules();

            if (! $this->publishNoerdContent()) {
                return self::FAILURE;
            }

            $this->applyUsesModules($usesModules);
            $this->writeEnvExample();

            if (! $this->runMigrationsAndSetupAdmin()) {
                return self::FAILURE;
            }

            $this->setUpHostFrontend();
            $this->runNpmBuild();

            if ($this->npmFailed) {
                $this->error('noerd is installed, but its frontend is not built: no page opens yet. Fix the npm error above and run noerd:install again.');

                return self::FAILURE;
            }

            $this->displayApplicationReady();

            return self::SUCCESS;
        } catch (Exception $e) {
            $this->error('Error installing noerd content: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Ask whether the project uses local modules; an existing config/noerd.php is the answer.
     *
     * @return bool|null null while the project answered already
     */
    protected function askUsesModules(): ?bool
    {
        if (File::exists(base_path('config/noerd.php'))) {
            $this->line('<comment>Modules:</comment> ' . (ModulesPath::projectUsesModules() ? ModulesPath::relative() : 'none') . ' (config/noerd.php, generators.search_modules)');

            if ($this->boolOption('modules') && ! ModulesPath::projectUsesModules()) {
                $this->warn('config/noerd.php exists already — its answer is not switched by noerd:install. Change it there by hand.');
            }

            return null;
        }

        return $this->boolOption('modules') || ($this->input->isInteractive() && confirm(
            label: 'Does this project use modules (' . ModulesPath::relative() . ')?',
            default: false,
            hint: 'No: you work in the project itself (app/, resources/).',
        ));
    }

    /**
     * Write the answer into the published config/noerd.php and apply it to this run.
     */
    protected function applyUsesModules(?bool $usesModules): void
    {
        $path = base_path('config/noerd.php');

        if ($usesModules === null || ! File::exists($path)) {
            return;
        }

        $literal = $usesModules ? 'true' : 'false';
        $pattern = "/('search_modules'\\s*=>\\s*)(true|false)/";
        $contents = File::get($path);

        if (preg_match($pattern, $contents, $match) !== 1) {
            $this->warn("config/noerd.php does not declare generators.search_modules the way the package ships it — set it to {$literal} by hand.");

            return;
        }

        if ($match[2] === $literal) {
            return;
        }

        File::put($path, (string) preg_replace($pattern, '${1}' . $literal, $contents, 1));
        config(['noerd.generators.search_modules' => $usesModules]);
        $this->line("<info>config/noerd.php:</info> generators.search_modules is {$literal}.");
    }

    protected function getModuleRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * List every NOERD_ variable in .env.example; a variable it names already stays as it is.
     */
    protected function writeEnvExample(): void
    {
        $added = EnvExample::addMissing(
            base_path('.env.example'),
            EnvExample::variables($this->getModuleRoot() . '/config/noerd.php', 'NOERD_'),
            'noerd (config/noerd.php)',
        );

        if ($added !== []) {
            $this->line('<info>Added ' . count($added) . ' NOERD_ variables to .env.example.</info>');
        }
    }

    /**
     * Create the first admin user; skipped without interaction, because it prompts for credentials.
     */
    protected function setupAdminUser(): void
    {
        $this->newLine();
        $this->info('Admin User Setup');
        $this->line('================');

        if (! $this->input->isInteractive()) {
            $this->line('<comment>Non-interactive run: skipping admin setup. Create one with: php artisan noerd:admin --name= --email= --password=</comment>');
            return;
        }

        if (NoerdUser::count() > 0) {
            $this->line('<comment>Users already exist, skipping. Promote one with: php artisan noerd:admin {user}</comment>');

            return;
        }

        if (! $this->confirm('Would you like to create an admin user now?', true)) {
            $this->line('Skipping admin user creation. Create one later with: php artisan noerd:admin');

            return;
        }

        $this->call('noerd:admin', ['--super-admin' => true]);
    }

    /**
     * Run the migrations, then create tenant and admin; false when the migration failed.
     */
    protected function runMigrationsAndSetupAdmin(): bool
    {
        $this->newLine();

        $shouldMigrate = $this->boolOption('migrate');

        if (! $shouldMigrate && ! $this->input->isInteractive()) {
            $this->line('<comment>Non-interactive run: skipping migrations. Pass --migrate to run them.</comment>');

            return true;
        }

        if (! $shouldMigrate && ! confirm(
            label: 'Run the migrations now?',
            default: true,
            hint: 'Needed for the admin user. No: run "php artisan migrate" later.',
        )) {
            $this->line('<comment>Skipping migrations. You can run them manually later with: php artisan migrate</comment>');
            $this->line('<comment>Note: You will need to run migrations before creating an admin user.</comment>');

            return true;
        }

        $this->line('Running migrations...');
        $this->newLine();

        $exitCode = $this->call('migrate', $this->input->isInteractive() ? [] : ['--force' => true, '--no-interaction' => true]);

        if ($exitCode !== self::SUCCESS) {
            $this->error("php artisan migrate failed (exit code {$exitCode}) — no tenant or admin user was created. Fix the error and run noerd:install again.");

            return false;
        }

        $this->newLine();

        // While no further tenant may be created, the first one is never shown, so it is created silently.
        if (NoerdTenant::count() === 0) {
            if (Tenancy::enabled()) {
                $this->call('noerd:make-tenant');
                $this->autoAssignAllApps();
            } else {
                app(TenantProvisioningService::class)->createFirst();
            }
        } elseif (Tenancy::multiple()) {
            $this->line('<comment>Tenant(s) already exist, skipping.</comment>');
        }

        $this->newLine();

        $this->setupAdminUser();

        return true;
    }

    /**
     * Ask to run the npm build; non-interactive runs build only with --build.
     */
    protected function runNpmBuild(): void
    {
        $this->newLine();

        if (! $this->frontendReady) {
            $this->line('<comment>Skipping npm: the frontend is not set up yet (see above).</comment>');

            return;
        }

        // Installed for a module: build at the end of that run, once the module's files are in place.
        if (ModuleInstallContext::isDependencyInstall()) {
            ModuleInstallContext::deferNpm($this->missingFrontendPackages, build: true);
            $this->line('<comment>The frontend build runs once the module installation has finished.</comment>');

            return;
        }

        $shouldBuild = $this->boolOption('build');
        $manualSteps = $this->missingFrontendPackages === []
            ? 'npm run build'
            : 'npm install ' . implode(' ', $this->missingFrontendPackages) . ' --save-dev && npm run build';

        if (! $shouldBuild && ! $this->input->isInteractive()) {
            $this->line('<comment>Non-interactive run: skipping npm. Pass --build to run it, or run: ' . $manualSteps . '</comment>');
            return;
        }

        $question = $this->missingFrontendPackages === []
            ? 'Would you like to run "npm run build" to compile frontend assets?'
            : 'Would you like to install the npm packages noerd needs and run "npm run build"?';

        if (! $shouldBuild && ! confirm($question, default: true)) {
            $this->line('<comment>Skipping npm. You can run it manually later with: ' . $manualSteps . '</comment>');
            return;
        }

        if ($this->missingFrontendPackages !== []) {
            $this->executeNpmInstall($this->missingFrontendPackages);
        }

        if (! $this->npmFailed) {
            $this->executeNpmBuild();
        }
    }

    /**
     * Display the "Application ready" callout, unless a module install will close with its own.
     */
    protected function displayApplicationReady(): void
    {
        if (ModuleInstallContext::isDependencyInstall()) {
            return;
        }

        $url = mb_rtrim((string) config('app.url'), '/');
        $appsUrl = $url . '/' . RoutePrefix::path('apps');

        callout('Application ready', [
            'You can start your local development using:',
            new NumberedList([
                'Run: php artisan dev',
                'Open: ' . new Link($appsUrl) . ' and log in with your admin user',
            ]),
            'New to noerd? Check out the ' . new Link('https://noerd.dev', 'documentation') . '.',
            'Now go build an amazing business app!',
        ]);
    }

    private function autoAssignAllApps(): void
    {
        // noerd:make-tenant may have been aborted.
        $tenant = NoerdTenant::first();

        if (! $tenant) {
            $this->line('<comment>No tenant was created, skipping the app assignment.</comment>');

            return;
        }

        foreach (NoerdApp::where('is_active', true)->orderBy('id')->get() as $app) {
            $tenant->assignApp($app);
        }

        $this->info("All apps auto-assigned to tenant '{$tenant->name}'.");
    }
}
