<?php

declare(strict_types=1);

namespace Noerd\Contracts;

/**
 * A check of another module that noerd:lint runs with its own.
 */
interface Linter
{
    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array;
}
