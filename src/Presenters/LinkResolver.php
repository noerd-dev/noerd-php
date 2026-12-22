<?php

declare(strict_types=1);

namespace Noerd\Presenters;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Noerd\Http\ResourceRoutes;

/**
 * Turns the route a YAML names into the link the client follows; the client never builds a URL.
 */
final class LinkResolver
{
    public const IN = ['modal', 'page', 'tab'];

    /**
     * The link of a YAML entry, or null for a route that is missing or opens no screen.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $values  what `$name` arguments read
     * @param  'modal'|'page'  $in  where a route without `in:` opens
     * @return array{url: string, modal: bool, newTab: bool}|null
     */
    public static function fromYaml(array $config, array $values = [], string $in = 'modal'): ?array
    {
        $named = is_string($config['in'] ?? null) ? $config['in'] : null;

        if (is_string($config['route'] ?? null) && $config['route'] !== '') {
            $url = self::url($config['route'], self::arguments(is_array($config['arguments'] ?? null) ? $config['arguments'] : [], $values));

            return $url === null ? null : ['url' => $url, 'modal' => ($named ?? $in) === 'modal', 'newTab' => $named === 'tab'];
        }

        $url = $config['url'] ?? null;

        if (is_string($url) && str_starts_with($url, '$')) {
            $url = data_get($values, mb_substr($url, 1));
        }

        return is_string($url) && $url !== '' ? ['url' => $url, 'modal' => $named === 'modal', 'newTab' => $named === 'tab'] : null;
    }

    /**
     * The link of a button with `lookup:` (a PDF, a spreadsheet), or null for one that is not offered.
     *
     * @param  array<string, mixed>  $entry
     * @param  list<string>  $offered
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $scope
     * @return array{url: string, modal: bool, newTab: bool}|null
     */
    public static function ofLookup(array $entry, array $offered, ?string $base, ?string $id, array $values = [], array $scope = []): ?array
    {
        if ($base === null || ! in_array($entry['lookup'], $offered, true)) {
            return null;
        }

        $arguments = [...self::arguments(is_array($entry['arguments'] ?? null) ? $entry['arguments'] : [], $values), 'lookup' => $entry['lookup'], ...$scope];

        return self::fromYaml([
            'route' => $id === null ? "{$base}.type-lookup" : "{$base}.lookup",
            'arguments' => $id === null ? $arguments : ['modelId' => $id, ...$arguments],
            'in' => 'tab',
        ]);
    }

    /**
     * The relative URL of a named route; without its record id it is the `.create` route.
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function url(string $name, array $arguments = []): ?string
    {
        $route = Route::getRoutes()->getByName($name);

        if ($route === null) {
            return null;
        }

        $arguments = array_filter($arguments, fn(mixed $value): bool => $value !== null && $value !== '');
        $required = array_diff($route->parameterNames(), array_keys($route->bindingFields()), self::optionalParameters($route->uri()));
        $missing = array_diff($required, array_keys($arguments));

        if ($missing !== []) {
            $create = Str::contains($name, '.') ? Str::beforeLast($name, '.') . '.create' : $name . '.create';

            return $create !== $name && Route::has($create) ? self::url($create, $arguments) : null;
        }

        return ResourceRoutes::opens($name) ? route($name, $arguments, false) : null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function arguments(array $arguments, array $values): array
    {
        $resolved = [];

        foreach ($arguments as $key => $value) {
            $resolved[(string) $key] = is_string($value) && str_starts_with($value, '$')
                ? data_get($values, mb_substr($value, 1))
                : $value;
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    private static function optionalParameters(string $uri): array
    {
        preg_match_all('/\{(\w+)\?\}/', $uri, $matches);

        return $matches[1];
    }
}
