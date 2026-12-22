<?php

declare(strict_types=1);

namespace Noerd\Data;

/**
 * Where a screen reads a number: a lookup with its arguments or a resource narrowed by filters.
 *
 * @internal
 */
final readonly class CountSource
{
    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $filters
     */
    private function __construct(
        public ?string $lookup,
        public ?string $resource,
        public array $arguments = [],
        public array $filters = [],
    ) {}

    public static function of(mixed $config): ?self
    {
        if (self::problem($config) !== null) {
            return null;
        }

        return new self(
            is_string($config['lookup'] ?? null) ? $config['lookup'] : null,
            is_string($config['resource'] ?? null) ? $config['resource'] : null,
            is_array($config['arguments'] ?? null) ? $config['arguments'] : [],
            is_array($config['filters'] ?? null) ? $config['filters'] : [],
        );
    }

    /**
     * What is wrong with a `count:` of a YAML, or null.
     */
    public static function problem(mixed $config): ?string
    {
        if (! is_array($config)) {
            return '`count:` names a `lookup:` (with `arguments:`) or a `resource:` (with `filters:`).';
        }

        $lookup = $config['lookup'] ?? null;
        $resource = $config['resource'] ?? null;

        if ($lookup !== null && $resource !== null) {
            return '`count:` names a `lookup:` or a `resource:`, never both.';
        }

        if ((! is_string($lookup) || $lookup === '') && (! is_string($resource) || $resource === '')) {
            return '`count:` names a `lookup:` (with `arguments:`) or a `resource:` (with `filters:`).';
        }

        foreach (['arguments', 'filters'] as $key) {
            if (array_key_exists($key, $config) && ! is_array($config[$key])) {
                return "`count.{$key}` is a map of names to values.";
            }
        }

        if ($lookup !== null && array_key_exists('filters', $config)) {
            return 'A lookup takes `arguments:`, a resource `filters:`.';
        }

        if ($resource !== null && array_key_exists('arguments', $config)) {
            return 'A resource takes `filters:`, a lookup `arguments:`.';
        }

        return null;
    }
}
