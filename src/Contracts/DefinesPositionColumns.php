<?php

declare(strict_types=1);

namespace Noerd\Contracts;

use Noerd\Data\Positions\PositionColumn;

/**
 * The columns of a position table an installation may relabel or move, never remove.
 */
interface DefinesPositionColumns
{
    /**
     * The columns in the order used when the YAML omits them.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @return array<int, PositionColumn>
     */
    public function columns(string $modelClass): array;

    /**
     * Model attributes that must never be declared as a column in the YAML.
     *
     * @return array<int, string>
     */
    public function forbidden(): array;
}
