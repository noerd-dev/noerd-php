<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Illuminate\Routing\Controller;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Noerd\Data\Screen;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\ComponentNaming;
use Noerd\Helpers\ModulesPath;
use Noerd\Middleware\AppAccessMiddleware;
use Noerd\Middleware\SetupMiddleware;
use Noerd\Resources\ResourceRegistry;

/**
 * Finds a second source of screen access beside the `apps:` / `access:` of a YAML.
 *
 * @internal
 */
final class ScreenAccessLinter
{
    public function __construct(
        private readonly Router $router,
        private readonly ResourceRegistry $registry,
    ) {}

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        return [...$this->routeGates(), ...$this->copies()];
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function routeGates(): array
    {
        $issues = [];
        $reported = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $screen = Screen::fromRoute($route);

            if ($screen === null || $screen->owner === null || is_subclass_of($screen->owner, Controller::class) || isset($reported[$screen->page])) {
                continue;
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                $middleware = (string) $middleware;

                if ($middleware === 'noerd.setup' || $middleware === SetupMiddleware::class
                    || str_starts_with($middleware, 'noerd.app') || str_starts_with($middleware, AppAccessMiddleware::class)) {
                    $reported[$screen->page] = true;
                    $issues[] = $this->issue((string) ($route->getName() ?? $route->uri()), 'middleware', sprintf(
                        'The page [%s] stands behind `%s`, but who may use it is the `apps:` / `access:` of its YAML: move the Route::noerd() line out of that group.',
                        $screen->page,
                        $middleware,
                    ));

                    break;
                }
            }
        }

        return $issues;
    }

    /**
     * A list or detail YAML in the folder of an app that does not own the screen is read by nobody.
     *
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function copies(): array
    {
        $issues = [];
        $screens = [];

        foreach ($this->registry->all() as $resource) {
            foreach (['lists' => $resource->listYaml(), 'details' => $resource->detailYaml()] as $folder => $component) {
                if ($component !== null && ($owner = ComponentNaming::ownerApp($component)) !== null) {
                    $subPath = $folder === 'lists' ? ComponentNaming::bareName($component) : ComponentNaming::detailSubPath($component);
                    $screens[$folder][$subPath][$owner] = $component;
                }
            }
        }

        foreach ($screens as $folder => $owners) {
            foreach ($owners as $subPath => $components) {
                foreach ($this->copiesOf($folder, (string) $subPath) as $app => $files) {
                    foreach (isset($components[$app]) ? [] : $files as $file) {
                        $issues[] = $this->issue($file, 'file', sprintf(
                            'Nobody reads this file: [%s] belongs to the app folder [%s]. Move what it changes into app-configs/%s/%s/%s.yml.',
                            reset($components),
                            array_key_first($components),
                            array_key_first($components),
                            $folder,
                            $subPath,
                        ));
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * @return array<string, list<string>> the files by app folder
     */
    private function copiesOf(string $folder, string $subPath): array
    {
        $files = [
            ...(glob(AppConfigsPath::absolute("*/{$folder}/{$subPath}.yml")) ?: []),
            ...(glob(ModulesPath::absolute("*/app-configs/*/{$folder}/{$subPath}.yml")) ?: []),
        ];

        return collect($files)
            ->groupBy(fn(string $file): string => basename(Str::beforeLast($file, "/{$folder}/{$subPath}.yml")))
            ->map(fn(Collection $group): array => $group->all())
            ->all();
    }

    /**
     * @return array{file: string, location: string, severity: string, message: string}
     */
    private function issue(string $file, string $location, string $message): array
    {
        return ['file' => $file, 'location' => $location, 'severity' => ConfigLinter::WARNING, 'message' => $message];
    }
}
