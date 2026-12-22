<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Contracts\Linter;

final class LinterRegistryService
{
    /** @var array<class-string<Linter>, class-string<Linter>> */
    private array $linters = [];

    /**
     * @param  class-string<Linter>  $linter
     */
    public function register(string $linter): void
    {
        $this->linters[$linter] = $linter;
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        $issues = [];

        foreach ($this->linters as $linter) {
            array_push($issues, ...app($linter)->lint());
        }

        return $issues;
    }
}
