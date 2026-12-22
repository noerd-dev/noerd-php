<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;

use Laravel\Prompts\Elements\Link;
use Laravel\Prompts\Elements\NumberedList;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use Noerd\Commands\Concerns\AsksForIcon;
use Noerd\Commands\Concerns\AsksForTenants;
use Noerd\Commands\Concerns\AsksForVendor;
use Noerd\Commands\Concerns\RestoresPromptMode;
use Noerd\Helpers\ModulesPath;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\StubPaths;
use Noerd\Helpers\TenantAppMigration;
use Noerd\Models\NoerdApp;
use Symfony\Component\Process\Process as SymfonyProcess;

final class MakeAppCommand extends Command
{
    use AsksForIcon;
    use AsksForTenants;
    use AsksForVendor;
    use RestoresPromptMode;

    protected $signature = 'noerd:make-app
                            {--title= : The display title of the app}
                            {--name= : The unique name of the app (e.g. INVENTORY)}
                            {--icon= : The Lucide icon of the app (name or lucide:name)}
                            {--route= : An existing route to open instead of the generated dashboard}
                            {--module : Scaffold the app as a module in app-modules/{app} instead of the project root}
                            {--vendor= : Vendor of that module; left out, the vendor of the project}';

    protected $description = 'Create a new app with its own dashboard that can be assigned to tenants';

    public function handle(): int
    {
        $title = $this->option('title');
        $name = $this->option('name');
        $icon = $this->option('icon');
        $route = $this->option('route');

        // A scripted call passes every option; an empty value is a validation error, not a prompt.
        $scripted = $title !== null && $name !== null && $icon !== null;
        $interactive = ! $scripted && $this->input->isInteractive();
        $asModule = (bool) $this->option('module');

        if ($interactive) {
            $this->info('Creating a new tenant app...');
            $this->newLine();

            if (! $asModule && ModulesPath::projectUsesModules()) {
                $asModule = select(
                    label: 'Where should the app be created?',
                    options: [
                        'root' => 'Project (app, routes/web.php, app-configs/{app})',
                        'module' => 'Module (app-modules/{app}, own Composer package)',
                    ],
                    default: 'root',
                ) === 'module';
            }

            $title ??= text(label: 'App Title (display name, e.g. Inventory Management)', placeholder: 'Inventory Management', required: true);
            $name ??= $this->normalizeAppName(text(label: 'App Name (unique identifier, e.g. INVENTORY)', placeholder: 'INVENTORY', required: true));
            $icon ??= $this->askForIcon();
        }

        if ($name) {
            $name = $this->normalizeAppName($name);
        }

        if (! $title || ! $name || ! $icon) {
            $this->error('All fields (title, name, icon) are required.');
            return self::FAILURE;
        }

        $icon = $this->normalizeIcon($icon);

        if (! preg_match('/^[A-Z][A-Z0-9]*(?:-[A-Z0-9]+)*$/', $name)) {
            $this->error('App name must start with a letter and contain only letters, digits and hyphens (e.g. INVENTORY, MY-APP, SHOP2).');
            return self::FAILURE;
        }

        if ($asModule) {
            return $this->createAsModule($title, $name, $icon, $interactive);
        }

        if (NoerdApp::where('name', $name)->exists()) {
            $this->error("App with name '{$name}' already exists.");
            return self::FAILURE;
        }

        $generateDashboard = ! $route;
        $route = $route ?: MakeDashboardCommand::routeNameFor($name);

        try {
            $tenantApp = $this->registerTenantApp($name, $title, $icon, $route);

            if ($generateDashboard) {
                $this->newLine();
                $this->call('noerd:make-dashboard', [
                    '--app' => Str::lower($name),
                    '--no-interaction' => true,
                ]);
            }

            $this->newLine();
            $this->info('Tenant app created successfully!');

            $this->table(['Field', 'Value'], [
                ['ID', $tenantApp->id],
                ['Title', $tenantApp->title],
                ['Name', $tenantApp->name],
                ['Icon', $tenantApp->icon],
                ['Route', $tenantApp->route],
                ['Created', $tenantApp->created_at->format('Y-m-d H:i:s')],
            ]);

            if ($interactive) {
                $this->askToAssignTenants($tenantApp);
            } else {
                $this->newLine();
                $this->comment('Assign it with "php artisan noerd:assign-apps-to-tenant --tenant=all --apps=' . $tenantApp->name . ' --migration".');
            }

            return self::SUCCESS;
        } catch (Exception $e) {
            $this->error("Failed to create tenant app: {$e->getMessage()}");
            return self::FAILURE;
        }
    }

    /**
     * Scaffold the app as a module; its generated install command registers the app.
     */
    private function createAsModule(string $title, string $name, string $icon, bool $interactive): int
    {
        if ($this->option('route')) {
            $this->error('The --route option cannot be combined with --module: a module ships its own dashboard route.');

            return self::FAILURE;
        }

        $moduleKey = Str::lower($name);
        $appKey = $name;
        $moduleDisplay = ModulesPath::relative() . "/{$moduleKey}";

        if (is_dir(ModulesPath::absolute($moduleKey))) {
            $this->error("Module directory already exists: {$moduleDisplay}");

            return self::FAILURE;
        }

        if (NoerdApp::where('name', $appKey)->exists()) {
            $this->error("App with name '{$appKey}' already exists.");

            return self::FAILURE;
        }

        $vendor = $this->resolveVendor(ask: $interactive);

        if ($vendor === null) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->line("<comment>Module:</comment> {$moduleDisplay}");
        $this->line("<comment>App key:</comment> {$appKey}");
        $this->newLine();

        $result = $this->call('noerd:make-module', [
            'name' => $moduleKey,
            '--vendor' => $vendor,
            '--title' => $title,
            '--icon' => $icon,
            '--no-hints' => $interactive,
            '--no-interaction' => true,
        ]);

        if ($result !== self::SUCCESS) {
            return self::FAILURE;
        }

        if (! $interactive) {
            return self::SUCCESS;
        }

        return $this->installModule("{$vendor}/{$moduleKey}", $moduleKey, $title) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Child processes: the install command exists only once Composer knows the package.
     */
    private function installModule(string $package, string $moduleKey, string $title): bool
    {
        $this->newLine();
        $this->line('<comment>Registering the module with Composer...</comment>');

        if (! $this->runChildProcess(['composer', 'update', $package, '--no-interaction', '--quiet'], stream: false)) {
            $this->error("composer update failed. Run it manually, then: php artisan noerd:install-{$moduleKey}");

            return false;
        }

        $this->line('<comment>Installing the app...</comment>');
        $this->newLine();

        $install = [PHP_BINARY, 'artisan', "noerd:install-{$moduleKey}", '--scaffold'];
        if (! SymfonyProcess::isTtySupported()) {
            // No terminal for the tenant selection: the app goes to every tenant.
            $install[] = '--no-interaction';
        }

        if (! $this->runChildProcess($install)) {
            $this->error("The install command failed. Run it manually: php artisan noerd:install-{$moduleKey}");

            return false;
        }

        $this->displayAppReady($moduleKey, $title);

        return true;
    }

    private function displayAppReady(string $moduleKey, string $title): void
    {
        $appsUrl = mb_rtrim((string) config('app.url'), '/') . '/' . RoutePrefix::path('apps');
        $makeResource = "php artisan noerd:make-resource {Model} --app={$moduleKey}";

        callout("{$title} is ready", [
            'The module lives in ' . ModulesPath::relative() . "/{$moduleKey} and is installed for the selected tenants.",
            new NumberedList([
                'Open: ' . new Link($appsUrl) . ' and pick the app',
                "Add a resource: create the model + migration in the module, then {$makeResource}",
            ]),
            'How modules work: ' . new Link('https://noerd.dev', 'documentation') . '.',
        ]);
    }

    /**
     * An argument list, never a shell string: the PHP binary may live in a path with spaces.
     *
     * @param  array<int, string>  $command
     */
    private function runChildProcess(array $command, bool $stream = true): bool
    {
        $process = Process::path(base_path())->timeout(600);

        if (! $stream) {
            $result = $process->run($command);

            if (! $result->successful()) {
                $this->output->write($result->errorOutput());
            }

            return $result->successful();
        }

        $result = $process
            ->tty(SymfonyProcess::isTtySupported())
            ->run($command, function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });

        return $result->successful();
    }

    /**
     * `My App`, `my_app` and `my-app` all become `MY-APP`.
     */
    private function normalizeAppName(string $name): string
    {
        return mb_strtoupper(mb_trim((string) preg_replace('/[\s_-]+/', '-', mb_trim($name)), '-'));
    }

    /**
     * Write the idempotent registering migration for other systems and the row directly; nothing is migrated here.
     */
    private function registerTenantApp(string $name, string $title, string $icon, string $route): NoerdApp
    {
        $moduleKey = Str::lower($name);
        $filename = TenantAppMigration::write(StubPaths::resolve('module/tenant-app-migration.stub'), $moduleKey, $name, $title, $icon, $route);
        $this->line("<info>✓ Migration published:</info> database/migrations/{$filename} — commit it, so a deployment registers the app");

        return NoerdApp::query()->create(['name' => $name, 'title' => $title, 'icon' => $icon, 'route' => $route, 'is_active' => true]);
    }

    private function askToAssignTenants(NoerdApp $tenantApp): void
    {
        $this->newLine();

        if (! confirm('The app is registered by a migration. Also write one that assigns it to tenants?', default: true)) {
            $this->comment("Assign it later with: php artisan noerd:assign-apps-to-tenant --apps={$tenantApp->name} [--migration]");

            return;
        }

        $tenants = $this->askTenantSelection((string) $tenantApp->name);

        if ($tenants === []) {
            $this->comment('No tenants selected.');

            return;
        }

        $filename = ProvisioningMigration::writeAppAssignments(
            [['action' => 'assign', 'apps' => [(string) $tenantApp->name], 'tenants' => $tenants]],
            'php artisan noerd:make-app',
        );
        $this->runWrittenMigration($filename);

        $this->line("<info>✓ Migration written and run:</info> database/migrations/{$filename} — commit it, so a deployment assigns the app");
    }
}
