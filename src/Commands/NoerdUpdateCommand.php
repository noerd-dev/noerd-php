<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Commands\Concerns\PublishesNoerdContent;
use Noerd\Lint\ConfigCopyLinter;
use Throwable;

/** @internal */
class NoerdUpdateCommand extends Command
{
    use PublishesNoerdContent;

    protected $signature = 'noerd:update
                            {--force : Overwrite the published setup YAML (lists, details, settings) without asking}
                            {--reset-navigation : Replace the setup and profile navigation with the package template}
                            {--dry-run : Only list what the update would change, write nothing}
                            {--build : Run npm build after update}';

    protected $description = 'Refresh the published setup app configs, config and frontend assets of an existing installation';

    public function handle(): int
    {
        if ($this->boolOption('dry-run')) {
            $this->info('Dry run: nothing is written.');
            $this->listChanges();

            return self::SUCCESS;
        }

        $this->info('Updating noerd content...');

        try {
            if (! $this->publishNoerdContent()) {
                return self::FAILURE;
            }

            if ($this->option('build')) {
                $this->newLine();
                $this->executeNpmBuild();
            }

            if ($this->npmFailed) {
                $this->error('The noerd content is updated, but the frontend is not built. Fix the npm error above and run: npm run build');

                return self::FAILURE;
            }

            $this->info('Noerd content successfully updated!');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Error updating noerd content: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    protected function getModuleRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function listChanges(): void
    {
        $configCopyLinter = app(ConfigCopyLinter::class);
        $groups = [
            'New files an update copies:' => $configCopyLinter->missing(),
            'Copies that differ from the package (an update asks, --force overwrites):' => $configCopyLinter->changed(),
        ];

        foreach (array_filter($groups) as $title => $files) {
            $this->line($title);

            foreach ($files as $file) {
                $this->line("  {$file}");
            }
        }

        if (array_filter($groups) === []) {
            $this->line('Every published YAML is as the packages ship it.');
        }
    }
}
