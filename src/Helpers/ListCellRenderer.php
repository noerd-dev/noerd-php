<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Closure;
use Illuminate\Support\Facades\Log;
use Noerd\Layout\ListCellFormatter;
use Noerd\Services\ListCellRendererRegistryService;

/**
 * Resolves the `cell:` key of a list column; an unknown renderer falls back to the column type.
 *
 * @internal
 */
final class ListCellRenderer
{
    /** @var array<string, true> */
    private static array $warned = [];

    /**
     * @param  array<string, mixed>  $column
     */
    public static function registeredView(array $column): ?string
    {
        return self::resolve($column, static fn(string $view): bool => true);
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array{value: mixed, text: string, row: mixed, column: array<string, mixed>}
     */
    public static function data(mixed $value, mixed $row, array $column): array
    {
        return [
            'value' => $value,
            'text' => ListCellFormatter::format($value, $column),
            'row' => $row,
            'column' => $column,
        ];
    }

    /**
     * @param  array<string, mixed>  $column
     * @param  Closure(string): bool  $available
     */
    private static function resolve(array $column, Closure $available): ?string
    {
        $key = $column['cell'] ?? null;

        if (! is_string($key) || $key === '') {
            return null;
        }

        $view = app(ListCellRendererRegistryService::class)->get($key);

        if ($view !== null && $available($view)) {
            return $view;
        }

        if (! isset(self::$warned[$key])) {
            self::$warned[$key] = true;
            Log::warning('List cell renderer is not available; the column renders by its type.', [
                'cell' => $key,
                'view' => $view,
            ]);
        }

        return null;
    }
}
