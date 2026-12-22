<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Console\Command;
use Noerd\Helpers\ModuleInstallContext;

trait RequiresNoerdInstallation
{
    /**
     * An install command runs noerd:install for the user; other commands only ask for it.
     */
    protected function ensureNoerdInstalled(): bool
    {
        if ($this->isNoerdInstalled()) {
            return true;
        }

        if ($this->shouldAutoInstallNoerd()) {
            return $this->installNoerdBase();
        }

        $this->line('');
        $this->error('Noerd base package has not been installed yet.');
        $this->line('');
        $this->info('Please run the following command first:');
        $this->line('  php artisan noerd:install');
        $this->line('');

        return false;
    }

    protected function shouldAutoInstallNoerd(): bool
    {
        return str_starts_with((string) $this->getName(), 'noerd:install');
    }

    protected function isNoerdInstalled(): bool
    {
        return file_exists(base_path('config/noerd.php'));
    }

    private function installNoerdBase(): bool
    {
        $this->line('');
        $this->info('Noerd base package has not been installed yet — running "php artisan noerd:install" first.');
        $this->line('');

        // As a dependency: the base installer leaves the frontend build and its closing callout to this command.
        $exitCode = (int) ModuleInstallContext::asDependency(
            fn(): int => $this->call('noerd:install', $this->noerdInstallOptions()),
        );

        if ($exitCode !== Command::SUCCESS || ! $this->isNoerdInstalled()) {
            $this->line('');
            $this->error('The noerd base installation did not complete.');
            $this->line('');
            $this->info('Please run the following command and try again:');
            $this->line('  php artisan noerd:install');
            $this->line('');

            return false;
        }

        $this->line('');
        $this->info('Noerd base package installed. Continuing...');
        $this->line('');

        return true;
    }

    /**
     * Options shared with noerd:install; Command::call() forwards the verbosity flags itself.
     *
     * @return array<string, bool>
     */
    private function noerdInstallOptions(): array
    {
        $options = [];

        foreach (['force', 'migrate', 'build'] as $option) {
            if ($this->getDefinition()->hasOption($option) && (bool) $this->option($option)) {
                $options['--' . $option] = true;
            }
        }

        return $options;
    }
}
