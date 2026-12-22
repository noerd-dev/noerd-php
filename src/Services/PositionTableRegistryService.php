<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Noerd\Contracts\DefinesPositionColumns;

/**
 * The column catalog and position model of each detail with a position table, keyed by bare component name.
 */
final class PositionTableRegistryService
{
    /** @var array<string, array{catalog: class-string<DefinesPositionColumns>, model: class-string<Model>}> */
    private array $tables = [];

    /**
     * @param  class-string<DefinesPositionColumns>  $catalogClass
     * @param  class-string<Model>  $modelClass
     */
    public function register(string $detailComponent, string $catalogClass, string $modelClass): void
    {
        $this->tables[self::key($detailComponent)] = [
            'catalog' => $catalogClass,
            'model' => $modelClass,
        ];
    }

    /**
     * @return array{catalog: class-string<DefinesPositionColumns>, model: class-string<Model>}|null
     */
    public function get(string $component): ?array
    {
        return $this->tables[self::key($component)] ?? null;
    }

    private static function key(string $component): string
    {
        return Str::afterLast($component, '::');
    }
}
