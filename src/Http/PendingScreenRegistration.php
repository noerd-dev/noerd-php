<?php

declare(strict_types=1);

namespace Noerd\Http;

use BadMethodCallException;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Noerd\CustomPages\CustomPage;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;
use Noerd\Http\Controllers\CustomPageController;
use Noerd\Http\Controllers\DashboardController;
use Noerd\Http\Controllers\DialogController;
use Noerd\Http\Controllers\ResourceController;
use Noerd\Http\Controllers\SettingsController;
use Noerd\Http\Controllers\StandaloneDialogController;
use Noerd\Middleware\ScreenAccessMiddleware;
use Noerd\Resources\Resource;

/**
 * The routes of one `Route::noerd()` line, registered once the line has ended.
 *
 * @method $this middleware(list<string>|string|null $middleware)
 * @method $this withoutMiddleware(list<string>|string $middleware)
 * @method $this where(array<string, string>|string $name, ?string $expression = null)
 * @method $this whereNumber(list<string>|string $parameters)
 * @method $this whereAlpha(list<string>|string $parameters)
 * @method $this whereAlphaNumeric(list<string>|string $parameters)
 * @method $this whereUuid(list<string>|string $parameters)
 * @method $this whereUlid(list<string>|string $parameters)
 * @method $this whereIn(list<string>|string $parameters, list<string|int> $values)
 * @method $this can(string $ability, list<mixed>|string $models = [])
 * @method $this scopeBindings()
 * @method $this withoutScopedBindings()
 */
final class PendingScreenRegistration
{
    private const ROUTE_METHODS = [
        'middleware', 'withoutMiddleware', 'where', 'whereNumber', 'whereAlpha', 'whereAlphaNumeric',
        'whereUuid', 'whereUlid', 'whereIn', 'can', 'scopeBindings', 'withoutScopedBindings',
    ];

    private ?string $name = null;

    /** @var list<string>|null */
    private ?array $only = null;

    /** @var list<string> */
    private array $except = [];

    /** @var list<array{string, array<int, mixed>}> */
    private array $calls = [];

    private bool $registered = false;

    /**
     * @param  list<Screen>  $screens
     */
    public function __construct(
        private readonly Router $router,
        private readonly string $uri,
        private readonly array $screens,
    ) {}

    public function __destruct()
    {
        $this->register();
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): self
    {
        if (! in_array($method, self::ROUTE_METHODS, true)) {
            throw new BadMethodCallException(sprintf('Route::noerd() has no option %s().', $method));
        }

        $this->calls[] = [$method, $arguments];

        return $this;
    }

    public static function baseOf(string $uri): string
    {
        return implode('.', array_filter(explode('/', $uri), fn(string $part): bool => $part !== '' && ! str_starts_with($part, '{')));
    }

    public function name(string $base): self
    {
        $this->name = $base;

        return $this;
    }

    /**
     * @param  list<string>|string  $routes
     */
    public function only(array|string $routes): self
    {
        $this->only = (array) $routes;

        return $this;
    }

    /**
     * @param  list<string>|string  $routes
     */
    public function except(array|string $routes): self
    {
        $this->except = (array) $routes;

        return $this;
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;
        $local = $this->name ?? self::baseOf($this->uri);
        $stack = $this->router->getGroupStack();
        $base = (end($stack)['as'] ?? '') . $local;

        foreach ($this->screens as $index => $screen) {
            $modelId = self::modelIdPattern($screen);

            foreach ($this->routes($screen, $base, recordRoutes: $index === 0) as [$methods, $uri, $uses, $suffix]) {
                if (! $this->keeps($suffix)) {
                    continue;
                }

                $route = $this->router->addRoute($methods, $uri, ['uses' => $uses, 'as' => $local . $suffix]);
                $route->metadata($screen->toMetadata($base))->where('modelId', $modelId)->middleware(ScreenAccessMiddleware::ALIAS);

                foreach ($this->calls as [$method, $arguments]) {
                    $route->{$method}(...$arguments);
                }
            }
        }
    }

    /**
     * Digits for a model with an incrementing integer key, else a ULID, UUID or other string key.
     */
    private static function modelIdPattern(Screen $screen): string
    {
        $resource = match (true) {
            $screen->ofResource() => $screen->resource,
            $screen->kind === ScreenKind::Custom && is_subclass_of((string) $screen->owner, CustomPage::class) => app((string) $screen->owner)->resource(),
            default => null,
        };

        return $resource === null || ! is_subclass_of($resource, Resource::class) || app($resource)->hasIntegerKey() ? '[0-9]+' : '[A-Za-z0-9_-]+';
    }

    private function keeps(string $suffix): bool
    {
        if ($suffix === '') {
            return true;
        }

        $route = explode('.', mb_ltrim($suffix, '.'))[0];

        return ($this->only === null || in_array($route, $this->only, true)) && ! in_array($route, $this->except, true);
    }

    /**
     * @return list<array{list<string>, string, string, string}>
     */
    private function routes(Screen $screen, string $base, bool $recordRoutes): array
    {
        $uri = mb_rtrim($this->uri, '/');
        $controller = ResourceController::class;
        $record = $recordRoutes && $screen->ofResource() ? $this->recordRoutes($screen, $base, $uri) : [];

        return match ($screen->kind) {
            ScreenKind::List => [
                [['GET', 'HEAD'], $uri, "{$controller}@index", '.index'],
                [['POST'], "{$uri}/bulk/{action}", "{$controller}@bulk", '.bulk'],
                [['POST'], "{$uri}/reorder", "{$controller}@reorder", '.reorder'],
                [['GET', 'HEAD'], "{$uri}/dialogs/{dialog}", DialogController::class . '@show', '.type-dialog'],
                [['POST'], "{$uri}/dialogs/{dialog}", DialogController::class . '@store', '.type-dialog.store'],
                ...$record,
            ],
            ScreenKind::Detail => [
                [['GET', 'HEAD'], "{$uri}/create", "{$controller}@create", '.create'],
                [['POST'], $uri, "{$controller}@store", '.store'],
                [['GET', 'HEAD'], "{$uri}/{modelId}", "{$controller}@show", '.show'],
                [['GET', 'HEAD'], "{$uri}/{modelId}/edit", "{$controller}@edit", '.edit'],
                [['PUT', 'PATCH'], "{$uri}/{modelId}", "{$controller}@update", '.update'],
                [['DELETE'], "{$uri}/{modelId}", "{$controller}@destroy", '.destroy'],
                [['POST'], "{$uri}/changed", "{$controller}@changed", '.changed'],
                ...$record,
            ],
            ScreenKind::Settings => [
                [['GET', 'HEAD'], $uri, SettingsController::class . '@show', ''],
                [['PUT'], $uri, SettingsController::class . '@update', '.update'],
            ],
            ScreenKind::Dashboard => [[['GET', 'HEAD'], $uri, DashboardController::class . '@__invoke', '']],
            ScreenKind::Custom => [
                [['GET', 'HEAD'], $uri, CustomPageController::class . '@show', ''],
                [['GET', 'HEAD', 'POST'], "{$uri}/tools/{tool}", CustomPageController::class . '@tool', '.tool'],
            ],
            ScreenKind::Dialog => [
                [['GET', 'HEAD'], $uri, StandaloneDialogController::class . '@show', ''],
                [['POST'], $uri, StandaloneDialogController::class . '@store', '.store'],
            ],
        };
    }

    /**
     * The action and dialog routes of one record, once per name base.
     *
     * @return list<array{list<string>, string, string, string}>
     */
    private function recordRoutes(Screen $screen, string $base, string $uri): array
    {
        $existing = $this->router->getRoutes()->getByName("{$base}.action");

        if ($existing !== null) {
            if (Screen::fromRoute($existing)?->resource !== $screen->resource) {
                throw new InvalidArgumentException(sprintf(
                    'The routes [%s.*] belong to another resource already; give %s another name base (->name()).',
                    $base,
                    $screen->resource,
                ));
            }

            return [];
        }

        return [
            [['POST'], "{$uri}/{modelId}/actions/{action}", ResourceController::class . '@action', '.action'],
            [['GET', 'HEAD'], "{$uri}/{modelId}/dialogs/{dialog}", DialogController::class . '@show', '.dialog'],
            [['POST'], "{$uri}/{modelId}/dialogs/{dialog}", DialogController::class . '@store', '.dialog.store'],
            [['GET', 'HEAD'], "{$uri}/{modelId}/lookups/{lookup}", ResourceController::class . '@lookup', '.lookup'],
            [['GET', 'HEAD'], "{$uri}/lookups/{lookup}", ResourceController::class . '@typeLookup', '.type-lookup'],
        ];
    }
}
