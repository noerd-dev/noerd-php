<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Database\Seeder;

/**
 * The demo seeders of the installed modules, each module after the modules it requires.
 */
final class DemoSeederRegistryService
{
    /** @var array<string, array{seeders: list<class-string<Seeder>>, requires: list<string>}> */
    private array $groups = [];

    /**
     * @param  list<class-string<Seeder>>  $seeders
     * @param  list<string>  $requires
     */
    public function add(array $seeders, string $package = '', array $requires = []): void
    {
        $group = $this->groups[$package] ?? ['seeders' => [], 'requires' => []];

        foreach ($seeders as $seeder) {
            if (! in_array($seeder, $group['seeders'], true)) {
                $group['seeders'][] = $seeder;
            }
        }

        $group['requires'] = array_values(array_unique([...$group['requires'], ...$requires]));
        $this->groups[$package] = $group;
    }

    /**
     * @return list<class-string<Seeder>>
     */
    public function all(): array
    {
        $ordered = [];
        $visiting = [];

        $visit = function (string $package) use (&$visit, &$ordered, &$visiting): void {
            if (isset($ordered[$package]) || isset($visiting[$package]) || ! isset($this->groups[$package])) {
                return;
            }

            $visiting[$package] = true;
            foreach ($this->groups[$package]['requires'] as $required) {
                $visit($required);
            }
            $ordered[$package] = $this->groups[$package]['seeders'];
        };

        foreach (array_keys($this->groups) as $package) {
            $visit($package);
        }

        return array_merge(...array_values($ordered) ?: [[]]);
    }
}
