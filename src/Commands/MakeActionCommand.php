<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Noerd\Commands\Concerns\GeneratesStepFiles;
use Noerd\Resources\Action;

final class MakeActionCommand extends Command
{
    use GeneratesStepFiles;

    protected $signature = 'noerd:make-action
        {name : Class name of the action (e.g. ArchiveCustomer)}
        {--resource= : Key of the resource it belongs to (e.g. customer)}
        {--app= : App whose project or module folder takes the class}
        {--without-record : It runs on no record}';

    protected $description = 'Generate an action: a step of a resource that runs at once, on every channel that offers it';

    public function handle(): int
    {
        $resource = $this->resourceClass();

        if ($resource === null || $this->selectApp($this->option('app')) !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->generate(function () use ($resource): void {
            $action = $this->writeStep('Actions', 'action.stub', Action::class, $resource);

            $this->line('Name it on a screen of the resource: `action: ' . Str::snake($action['short']) . '` on a button, in the row menu or in `bulkActions:`.');
        });
    }
}
