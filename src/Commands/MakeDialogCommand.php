<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Noerd\Commands\Concerns\GeneratesStepFiles;
use Noerd\Resources\Dialog;

final class MakeDialogCommand extends Command
{
    use GeneratesStepFiles;

    protected $signature = 'noerd:make-dialog
        {name : Class name of the dialog (e.g. OnboardCustomer)}
        {--resource= : Key of the resource it belongs to; left out, the dialog stands alone}
        {--app= : App whose project or module folder takes the class and its YAML}
        {--without-record : It runs on no record of the resource}';

    protected $description = 'Generate a dialog: its class and its dialog YAML, and for a dialog without a resource its Route::noerd() line';

    public function handle(): int
    {
        $standsAlone = $this->option('resource') === null;
        $resource = $standsAlone ? null : $this->resourceClass();

        if ((! $standsAlone && $resource === null) || $this->selectApp($this->option('app')) !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->generate(function () use ($resource): void {
            $dialog = $this->writeStep('Dialogs', $resource === null ? 'dialog.stub' : 'dialog-resource.stub', Dialog::class, $resource);
            $this->initializeFromEntity($dialog['short']);
            $this->writeYaml("dialogs/{$this->entity}-dialog.yml", $this->dialogYaml($resource === null));

            if ($resource !== null) {
                $this->line('Name it on a screen of the resource: `dialog: ' . Str::snake($dialog['short']) . '` on a button, in the row menu or in `bulkActions:`.');

                return;
            }

            $this->addPageRoute($dialog['class']);
            $this->addPageNavigation();
        });
    }

    private function dialogYaml(bool $standsAlone): string
    {
        return implode("\n", [
            'title: ' . Str::headline($this->entity),
            ...($standsAlone ? $this->accessLines() : []),
            'channels:',
            '  - screen',
            '  #- mcp',
            'fields:',
            '  - field: name',
            '    label: Name',
            '    type: text',
            '    required: true',
            '',
        ]);
    }
}
