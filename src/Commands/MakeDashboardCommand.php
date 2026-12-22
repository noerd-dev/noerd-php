<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Noerd\Commands\Concerns\GeneratesResourceFiles;
use Noerd\Dashboard\Dashboard;
use Noerd\Helpers\AppConfigFolders;
use Noerd\Helpers\StubPaths;
use Noerd\Models\NoerdApp;

final class MakeDashboardCommand extends Command
{
    use GeneratesResourceFiles;

    protected $signature = 'noerd:make-dashboard {--app= : App the dashboard opens (e.g. sales)}';

    protected $description = 'Generate the dashboard of an app: its class, its page and the route the app opens with';

    public static function routeNameFor(string $app): string
    {
        return Str::lower($app);
    }

    public static function dashboardClassFor(string $app): string
    {
        return Str::studly($app) . 'Dashboard';
    }

    /**
     * The name of its dashboard YAML (`dashboards/sales-dashboard.yml`).
     */
    public static function yamlNameFor(string $app): string
    {
        return Str::kebab(self::dashboardClassFor($app));
    }

    public function handle(): int
    {
        if ($this->selectApp($this->option('app')) !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->generate(function (): void {
            $route = self::routeNameFor($this->appConfigName);

            $this->addRoute('', $route, $this->createDashboard());
            $this->createMissingNavigations();
            $this->addNavigation(['title' => 'Dashboard', 'route' => $route, 'icon' => 'house'], first: true);
        });
    }

    /**
     * @return class-string
     */
    private function createDashboard(): string
    {
        $target = $this->classTarget('Dashboards', self::dashboardClassFor($this->appConfigName), [Dashboard::class]);

        $title = NoerdApp::query()
            ->where('name', mb_strtoupper($this->appConfigName))
            ->value('title') ?: Str::headline($this->appConfigName);

        $this->writeStubs([$target['path'] => 'dashboard.stub', $this->pagePath($target['short']) => 'pages/dashboard.stub'], $target['replacements']);

        $this->writeYaml('dashboards/' . self::yamlNameFor($this->appConfigName) . '.yml', strtr(
            (string) file_get_contents(StubPaths::resolve('resource/dashboard.yml.stub')),
            ['{{AppTitle}}' => str_replace("'", "''", (string) $title), '{{access}}' => implode("\n", $this->accessLines())],
        ));

        $this->reportPageRegistration();

        return $target['class'];
    }

    private function createMissingNavigations(): void
    {
        foreach ($this->yamlBasePaths() as $base) {
            if ($this->filesystem->exists("{$base}/navigation.yml")) {
                continue;
            }

            $this->filesystem->ensureDirectoryExists($base);
            $this->filesystem->put("{$base}/navigation.yml", "blocks: []\n");
            AppConfigFolders::ensureForApp($base);
            $this->line("<info>Created:</info> {$base}/navigation.yml");
        }
    }
}
