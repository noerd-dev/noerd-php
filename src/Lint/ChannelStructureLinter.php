<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Noerd\Data\Screen;
use Noerd\Enums\OutsideChannels;
use Noerd\Helpers\NoerdAuth;
use Noerd\Http\ResourceRoutes;
use Noerd\Resources\Operation;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\ChannelCatalogService;
use Noerd\Settings\SettingsRegistry;
use ReflectionClass;
use Throwable;

/**
 * Finds writes that pass the channel catalog by (`noerd:channels`).
 *
 * @internal
 */
final class ChannelStructureLinter
{
    private const WRITES = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly Router $router,
        private readonly ResourceRegistry $registry,
        private readonly SettingsRegistry $settings,
    ) {}

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        return [...$this->routes(), ...$this->screenSteps(), ...$this->settingsPages()];
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function routes(): array
    {
        // The names of the host's middleware (`auth`) reach the router with the HTTP kernel, which no command resolves.
        app(Kernel::class);

        $issues = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $name = (string) ($route->getName() ?? $route->uri());

            if (array_intersect($route->methods(), self::WRITES) === [] || OutsideChannels::of($route) !== null || ! $this->isBehindNoerdGuard($route) || $this->isResourceWrite($route, $name)) {
                continue;
            }

            $issues[] = $this->issue($this->fileOf($route->getControllerClass()), $name, sprintf(
                'The route [%s] writes outside the resources: no channel but this screen reaches it. Make it an operation of the resource (the dialog of a create as `{base}.create` / `{base}.store`), an action class a YAML names, or name its reason with ->outsideChannels().',
                $name,
            ));
        }

        return $issues;
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function screenSteps(): array
    {
        try {
            $tenantId = ChannelCatalogService::yamlTenant();
        } catch (Throwable) {
            $tenantId = null;
        }

        if ($tenantId === null) {
            return [];
        }

        $issues = [];
        $gateway = app(ResourceGateway::class);

        foreach ($this->registry->all() as $resource) {
            try {
                $unknown = $gateway->unknownScreenActions($resource->key(), new ResourceContext($tenantId, ResourceContext::SCREEN));
                $unknownLookups = $gateway->unknownScreenLookups($resource->key(), new ResourceContext($tenantId, ResourceContext::SCREEN));
            } catch (Throwable) {
                continue;
            }

            foreach ($unknownLookups as $name) {
                $issues[] = $this->issue($this->fileOf($resource::class), "{$resource->key()} → {$name}", sprintf(
                    'A screen of [%s] names the lookup [%s], which no class in a Lookups folder answers for the resource — the value is not shown. Add the class or remove the name.',
                    $resource->key(),
                    $name,
                ));
            }

            foreach ($unknown as $name) {
                $issues[] = $this->issue($this->fileOf($resource::class), "{$resource->key()} → {$name}", sprintf(
                    'A screen of [%s] names the step [%s], which is no action of the resource — it runs on no channel. Make it an action class in src/Actions/, or link a page with route:.',
                    $resource->key(),
                    $name,
                ));
            }
        }

        return $issues;
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function settingsPages(): array
    {
        $routed = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $screen = Screen::fromRoute($route);

            if ($screen?->settings !== null) {
                $routed[$screen->settings] = true;
            }
        }

        $issues = [];

        foreach ($this->settings->keys() as $key) {
            if (! isset($routed[$key])) {
                $class = $this->settings->classOf($key);
                $issues[] = $this->issue($class === null ? 'settings' : $this->fileOf($class), $key, sprintf(
                    'The settings [%s] have no page of Route::noerd(): register it there (its settings class finds the YAML by its name, or $yaml names it), so the catalog and MCP see the same form.',
                    $key,
                ));
            }
        }

        return $issues;
    }

    private function isBehindNoerdGuard(Route $route): bool
    {
        foreach (array_filter($this->router->gatherRouteMiddleware($route), is_string(...)) as $middleware) {
            [$class, $guards] = [Str::before($middleware, ':'), Str::after($middleware, ':')];

            if (is_a($class, Authenticate::class, true)
                && in_array(NoerdAuth::guardName(), $guards === $middleware ? [config('auth.defaults.guard')] : explode(',', $guards), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A route of `Route::noerd()`, or a store, update or destroy of the operation its resource offers.
     */
    private function isResourceWrite(Route $route, string $name): bool
    {
        if (Screen::fromRoute($route) !== null) {
            return true;
        }

        $operation = match (Str::afterLast($name, '.')) {
            'store' => Operation::Create,
            'update' => Operation::Update,
            'destroy' => Operation::Delete,
            default => null,
        };
        $action = $this->router->getRoutes()->getByName(Str::beforeLast($name, '.') . '.action');
        $key = $action === null ? null : ResourceRoutes::resourceKeyOf($action);

        return $operation !== null
            && $key !== null
            && in_array($operation, $this->registry->get($key)->operations(), true);
    }

    private function fileOf(?string $class): string
    {
        if ($class === null || ! class_exists($class)) {
            return 'routes';
        }

        return (string) (new ReflectionClass($class))->getFileName();
    }

    /**
     * @return array{file: string, location: string, severity: string, message: string}
     */
    private function issue(string $file, string $location, string $message): array
    {
        return ['file' => $file, 'location' => $location, 'severity' => ConfigLinter::WARNING, 'message' => $message];
    }
}
