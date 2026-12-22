<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Illuminate\Support\Facades\File;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\Definition\ResourceDirectory;

/**
 * An empty project as the base path, so a generator writes nothing into the skeleton the other tests read.
 */
trait UsesThrowawayProject
{
    protected string $projectPath;

    private string $skeletonPath;

    protected function startThrowawayProject(): void
    {
        $this->skeletonPath = $this->app->basePath();
        $this->projectPath = storage_path('framework/testing/zz-project');

        File::deleteDirectory($this->projectPath);
        foreach (['app-configs', 'app-modules', 'config', 'database/migrations', 'routes'] as $folder) {
            File::ensureDirectoryExists("{$this->projectPath}/{$folder}");
        }
        File::put("{$this->projectPath}/config/noerd.php", "<?php\n\nreturn [];\n");
        File::put("{$this->projectPath}/routes/web.php", "<?php\n");
        File::put("{$this->projectPath}/composer.json", '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');

        $this->app->setBasePath($this->projectPath);
        StaticConfigHelper::flushRuntimeCaches();
    }

    protected function addProjectApp(string $app): void
    {
        $this->writeNavigation("{$this->projectPath}/app-configs/{$app}", $app);
    }

    /**
     * A module as noerd:make-module lays it out, as far as the generators read it.
     */
    protected function addProjectModule(string $name, string $namespace): string
    {
        $module = "{$this->projectPath}/app-modules/{$name}";

        $this->writeNavigation("{$module}/app-configs/{$name}", $name);
        File::ensureDirectoryExists("{$module}/routes");
        File::put("{$module}/routes/{$name}-routes.php", "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n");
        File::put("{$module}/composer.json", json_encode(['name' => "noerd/{$name}", 'autoload' => ['psr-4' => [$namespace => 'src/']]]));
        $this->addProjectApp($name);

        return $module;
    }

    protected function tearDownUsesThrowawayProject(): void
    {
        if (! isset($this->projectPath)) {
            return;
        }

        $this->app->setBasePath($this->skeletonPath);
        File::deleteDirectory($this->projectPath);
        ResourceNamespace::forget('App\\');
        app(ResourceDirectory::class)->forget();
        StaticConfigHelper::flushRuntimeCaches();
    }

    private function writeNavigation(string $folder, string $route): void
    {
        File::ensureDirectoryExists($folder);
        File::put("{$folder}/navigation.yml", "blocks:\n  - title: Overview\n    entries:\n      - title: Dashboard\n        route: {$route}\n        icon: house\n");
    }
}
