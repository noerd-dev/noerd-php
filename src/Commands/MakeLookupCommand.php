<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Noerd\Commands\Concerns\GeneratesStepFiles;
use Noerd\Resources\Lookup;

final class MakeLookupCommand extends Command
{
    use GeneratesStepFiles;

    protected $signature = 'noerd:make-lookup
        {name : Class name of the lookup (e.g. OpenOrderCount)}
        {--resource= : Key of the resource it reads (e.g. customer)}
        {--app= : App whose project or module folder takes the class}
        {--without-record : It reads no single record}';

    protected $description = 'Generate a lookup: a value of a resource a screen reads and every channel offers';

    public function handle(): int
    {
        $resource = $this->resourceClass();

        if ($resource === null || $this->selectApp($this->option('app')) !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->generate(function () use ($resource): void {
            $lookup = $this->writeStep('Lookups', 'lookup.stub', Lookup::class, $resource);

            $this->line('Name it on a screen: `count: {lookup: ' . Str::snake($lookup['short']) . '}` or `lookups:` of the list or detail YAML.');
        });
    }
}
