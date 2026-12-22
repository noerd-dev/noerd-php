<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Str;

/**
 * Naming convention between a list and its record, the fallback when a definition names neither.
 */
final class ComponentNaming
{
    /**
     * `sales::orders.open-orders-list` becomes `open-orders-list`.
     */
    public static function bareName(string $component): string
    {
        return Str::afterLast(Str::afterLast($component, '::'), '.');
    }

    /**
     * `sales::orders-list` becomes `sales::order-detail`.
     */
    public static function pairedDetail(string $listComponent): ?string
    {
        $entity = self::listEntity($listComponent);

        if ($entity === null) {
            return null;
        }

        $prefix = Str::beforeLast($listComponent, self::bareName($listComponent));

        return $prefix . $entity . '-detail';
    }

    public static function withoutNamespace(string $component): string
    {
        return str_contains($component, '::') ? explode('::', $component, 2)[1] : $component;
    }

    /**
     * A namespaced component stays resolvable even when the tenant lacks its app; the core's lie in `setup`.
     */
    public static function ownerApp(string $component): ?string
    {
        if (! str_contains($component, '::')) {
            return null;
        }

        $namespace = mb_strtolower(explode('::', $component, 2)[0]);

        return $namespace === 'noerd' ? 'setup' : $namespace;
    }

    /**
     * Dots map to directories; details only, list YAMLs resolve flat by bareName().
     */
    public static function detailSubPath(string $component): string
    {
        return str_replace('.', DIRECTORY_SEPARATOR, self::withoutNamespace($component));
    }

    /**
     * Only the last `-list` is the suffix: an entity may itself end in "list".
     */
    private static function listEntity(string $listComponent): ?string
    {
        $name = self::bareName($listComponent);

        if (! Str::endsWith($name, '-list')) {
            return null;
        }

        return Str::singular(Str::beforeLast($name, '-list'));
    }
}
