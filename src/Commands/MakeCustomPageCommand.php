<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Commands\Concerns\GeneratesResourceFiles;

final class MakeCustomPageCommand extends Command
{
    use GeneratesResourceFiles;

    protected $signature = 'noerd:make-custom-page
        {name : Name of the page (e.g. sent-mails)}
        {--app= : App the page belongs to (e.g. sales)}';

    protected $description = 'Generate a custom page: its class, its custom YAML, its page and its Route::noerd() line (no model required)';

    public function handle(): int
    {
        if ($this->selectApp($this->option('app')) !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->generate(function (): void {
            $this->addPageRoute($this->createPage((string) $this->argument('name')));
            $this->addPageNavigation();

            $this->newLine();
            $this->line('Run "npm run build" (or keep "npm run dev" running) so the frontend knows the new page.');
        });
    }
}
