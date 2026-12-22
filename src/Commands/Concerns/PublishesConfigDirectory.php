<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Exception;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Publish a config directory recursively; overwrites leave no `.bak`, version control keeps the history.
 */
trait PublishesConfigDirectory
{
    /**
     * @param  list<string>  $except
     * @return array{created_dirs: int, copied_files: int, skipped_files: int, overwritten_files: int}
     */
    protected function publishConfigDirectory(string $sourceDir, string $targetDir, ?string $displayBase = null, bool $quiet = false, bool $keepExisting = false, array $except = []): array
    {
        $results = [
            'created_dirs' => 0,
            'copied_files' => 0,
            'skipped_files' => 0,
            'overwritten_files' => 0,
        ];

        $display = function (string $path) use ($targetDir, $displayBase): string {
            if ($displayBase !== null) {
                return str_replace($displayBase . DIRECTORY_SEPARATOR, '', $path);
            }

            return mb_substr($path, mb_strlen($targetDir) + 1) ?: $path;
        };

        if (! File::isDirectory($targetDir)) {
            if (! File::makeDirectory($targetDir, 0755, true)) {
                throw new Exception("Failed to create directory: {$targetDir}");
            }
            if (! $quiet) {
                $this->line('<info>Created directory:</info> ' . $display($targetDir));
            }
            $results['created_dirs']++;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            $sourcePath = $item->getPathname();
            $relativePath = mb_substr($sourcePath, mb_strlen($sourceDir) + 1);
            $targetPath = $targetDir . DIRECTORY_SEPARATOR . $relativePath;
            $displayPath = $display($targetPath);

            if ($item->isDir()) {
                if (! File::isDirectory($targetPath)) {
                    if (! File::makeDirectory($targetPath, 0755, true)) {
                        throw new Exception("Failed to create directory: {$targetPath}");
                    }
                    if (! $quiet) {
                        $this->line("<info>Created directory:</info> {$displayPath}");
                    }
                    $results['created_dirs']++;
                }

                continue;
            }

            if (in_array($relativePath, $except, true)) {
                continue;
            }

            $results[$this->publishFile($sourcePath, $targetPath, $displayPath, $quiet, $keepExisting)]++;
        }

        return $results;
    }

    /**
     * @param  array{created_dirs: int, copied_files: int, skipped_files: int, overwritten_files: int}  $results
     */
    protected function displayPublishSummary(array $results): void
    {
        $this->line('');
        $this->info('Installation Summary:');
        $this->table(
            ['Operation', 'Count'],
            [
                ['Directories created', $results['created_dirs']],
                ['Files copied', $results['copied_files']],
                ['Files overwritten', $results['overwritten_files']],
                ['Files skipped', $results['skipped_files']],
            ],
        );
    }

    /**
     * Publish one file; `$quiet` drops only the per-file line, never the prompt.
     *
     * @return 'copied_files'|'skipped_files'|'overwritten_files'
     */
    private function publishFile(string $sourcePath, string $targetPath, string $displayPath, bool $quiet = false, bool $keepExisting = false): string
    {
        $outcome = 'copied_files';

        if (File::exists($targetPath)) {
            if ($keepExisting && ! $this->option('force')) {
                return 'skipped_files';
            }

            if (! $this->option('force')) {
                $choice = $this->choice(
                    "File already exists: {$displayPath}. What do you want to do?",
                    ['skip', 'overwrite', 'overwrite-all'],
                    'skip',
                );

                if ($choice === 'skip') {
                    if (! $quiet) {
                        $this->line("<comment>Skipped:</comment> {$displayPath}");
                    }

                    return 'skipped_files';
                }

                if ($choice === 'overwrite-all') {
                    $this->input->setOption('force', true);
                }
            }

            if (! $quiet) {
                $this->line("<comment>Overwriting:</comment> {$displayPath}");
            }
            $outcome = 'overwritten_files';
        } elseif (! $quiet) {
            $this->line("<info>Copying:</info> {$displayPath}");
        }

        File::ensureDirectoryExists(dirname($targetPath));

        if (! File::copy($sourcePath, $targetPath)) {
            throw new Exception("Failed to copy file: {$sourcePath} to {$targetPath}");
        }

        return $outcome;
    }
}
