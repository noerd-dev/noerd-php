<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Facades\File;
use Noerd\Helpers\AppConfigsPath;
use Throwable;

/**
 * Publish a module's config files and setup YAML; an update never overwrites a host config, not even with --force.
 */
trait PublishesModuleConfig
{
    abstract protected function getModuleRoot(): string;

    /**
     * A list entry names a file of {module}/config/; a keyed entry maps the target name to a source path.
     *
     * @return array<int|string, string>
     */
    protected function getConfigFiles(): array
    {
        return [];
    }

    protected function publishModuleConfigs(bool $update = false): void
    {
        foreach ($this->getConfigFiles() as $target => $source) {
            if (is_int($target)) {
                $target = $source;
                $source = 'config/' . $source;
            }

            $this->publishModuleConfig(
                $this->getModuleRoot() . DIRECTORY_SEPARATOR . $source,
                config_path($target),
                $update,
            );
        }
    }

    /**
     * Existing files are kept unless --force, so the step stays prompt-free; the navigation is never copied.
     */
    protected function publishSetupConfigs(): void
    {
        $sourceDir = $this->getModuleRoot() . '/app-configs/setup';

        if (! is_dir($sourceDir)) {
            return;
        }

        $this->publishConfigDirectory(
            $sourceDir,
            AppConfigsPath::absolute('setup'),
            AppConfigsPath::absolute(),
            keepExisting: true,
            except: ['navigation.yml'],
        );
    }

    private function publishModuleConfig(string $sourcePath, string $targetPath, bool $update = false): void
    {
        $displayPath = 'config/' . basename($targetPath);

        if (! File::exists($sourcePath)) {
            $this->warn("Config source not found: {$sourcePath}");

            return;
        }

        if (File::exists($targetPath)) {
            if ($update) {
                $this->reportMissingConfigKeys($sourcePath, $targetPath, $displayPath);

                return;
            }

            $overwrite = (bool) $this->option('force')
                || ($this->input->isInteractive()
                    && $this->confirm("Config file {$displayPath} already exists. Overwrite?", false));

            if (! $overwrite) {
                $this->line("<comment>Kept existing config file:</comment> {$displayPath}");

                return;
            }
        }

        File::ensureDirectoryExists(dirname($targetPath));
        File::copy($sourcePath, $targetPath);
        $this->line("<info>Published config file:</info> {$displayPath}");
    }

    /**
     * Empty when either file cannot be evaluated.
     *
     * @return list<string>
     */
    private function missingConfigKeys(string $sourcePath, string $targetPath): array
    {
        try {
            $shipped = require $sourcePath;
            $current = require $targetPath;
        } catch (Throwable) {
            return [];
        }

        if (! is_array($shipped) || ! is_array($current)) {
            return [];
        }

        return array_map(strval(...), array_keys(array_diff_key($shipped, $current)));
    }

    private function reportMissingConfigKeys(string $sourcePath, string $targetPath, string $displayPath): void
    {
        $missing = $this->missingConfigKeys($sourcePath, $targetPath);

        if ($missing !== []) {
            $this->line("<comment>{$displayPath} does not declare: " . implode(', ', $missing) . ' (the package defaults apply).</comment>');
        }
    }
}
