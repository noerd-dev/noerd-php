<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Facades\Process;
use Noerd\Helpers\ModuleInstallContext;

/**
 * Run npm in the project root, streaming output to the terminal.
 */
trait RunsNpmBuild
{
    protected bool $npmFailed = false;

    protected function executeNpmBuild(): void
    {
        $this->line('Running npm run build...');
        $this->newLine();

        $result = Process::path(base_path())
            ->timeout(600)
            ->run('npm run build', function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });

        $this->newLine();
        if ($result->successful()) {
            $this->info('Frontend assets compiled successfully!');
        } else {
            $this->npmFailed = true;
            $this->warn('npm run build finished with errors. You may need to run it manually.');
        }
    }

    /**
     * @param  array<int, string>  $packages
     */
    protected function installNpmPackages(array $packages): void
    {
        if ($packages === []) {
            $this->line('<comment>All required npm packages are already declared.</comment>');

            return;
        }

        // Installing for a module: node runs at the end of that run, once the module's files are in place.
        if (ModuleInstallContext::isDependencyInstall()) {
            ModuleInstallContext::deferNpm($packages);
            $this->line('<comment>npm runs once the module installation has finished.</comment>');

            return;
        }

        $this->executeNpmInstall($packages);
    }

    /**
     * @param  array<int, string>  $packages
     */
    protected function executeNpmInstall(array $packages): void
    {
        $this->line('<comment>Installing npm packages...</comment>');

        $result = Process::path(base_path())
            ->timeout(300)
            ->run(array_merge(['npm', 'install'], $packages, ['--save-dev']));

        if ($result->failed()) {
            $this->npmFailed = true;
            $this->warn('Failed to install npm packages:');
            $this->warn(mb_trim($result->errorOutput() ?: $result->output()));
            $this->warn('You may need to run the following manually:');
            $this->warn('npm install ' . implode(' ', $packages) . ' --save-dev');
        } else {
            $this->line('<info>NPM packages installed successfully.</info>');
        }
    }

    /**
     * Run the npm work a nested base installation handed over, at the end of the outer run.
     */
    protected function installDeferredNpmPackages(): void
    {
        $packages = ModuleInstallContext::takeDeferredNpmPackages();

        if ($packages === []) {
            return;
        }

        $this->line('');
        $this->installNpmPackages($packages);
    }
}
