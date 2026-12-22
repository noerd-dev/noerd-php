<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Facades\File;
use Noerd\Helpers\ModulesPath;

/**
 * Prepares the host for a local module: the path repository, the test suite and the test helpers.
 */
trait PreparesModuleWorkspace
{
    protected function prepareModuleWorkspace(): void
    {
        File::ensureDirectoryExists(ModulesPath::absolute());

        $this->ensureModulePathRepository();
        $this->ensureModulesTestsuite();
        $this->ensureTestHelpersLoaded();
    }

    /**
     * Add the `{modules}/*` path repository to the host's composer.json.
     *
     * The file is decoded into objects, so an empty `{}` of the host is written back unchanged.
     */
    private function ensureModulePathRepository(): void
    {
        $modules = ModulesPath::relative();
        $composerPath = base_path('composer.json');

        if (! File::exists($composerPath)) {
            $this->warn("composer.json not found, skipping the {$modules} path repository.");

            return;
        }

        $composer = json_decode((string) File::get($composerPath));

        if (! is_object($composer)) {
            $this->warn("Failed to parse composer.json, skipping the {$modules} path repository.");

            return;
        }

        $repositories = $composer->repositories ?? [];

        foreach ((array) $repositories as $repository) {
            if (is_object($repository)
                && ($repository->type ?? null) === 'path'
                && preg_replace('#^\./#', '', (string) ($repository->url ?? '')) === "{$modules}/*") {
                return;
            }
        }

        $repository = (object) [
            'type' => 'path',
            'url' => "{$modules}/*",
            'options' => (object) ['symlink' => true],
        ];

        if (is_object($repositories)) {
            $repositories->{$modules} = $repository;
        } else {
            $repositories[] = $repository;
        }

        $composer->repositories = $repositories;

        File::put(
            $composerPath,
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );

        $this->line("<info>Updated:</info> composer.json (added the {$modules}/* path repository)");
    }

    /**
     * Add the modules testsuite to the host's phpunit.xml.
     */
    private function ensureModulesTestsuite(): void
    {
        $modules = ModulesPath::relative();
        $phpunitPath = base_path('phpunit.xml');

        if (! File::exists($phpunitPath)) {
            return;
        }

        $content = File::get($phpunitPath);

        if (str_contains($content, "./{$modules}/*/tests")) {
            return;
        }

        $testsuite = "        <testsuite name=\"Modules\"><directory suffix=\"Test.php\">./{$modules}/*/tests</directory></testsuite>";

        if (! str_contains($content, '</testsuites>')) {
            $this->warn('Could not find </testsuites> in phpunit.xml. Please add the following testsuite manually:');
            $this->line($testsuite);

            return;
        }

        File::put($phpunitPath, str_replace('</testsuites>', $testsuite . "\n    </testsuites>", $content));
        $this->line("<info>Updated:</info> phpunit.xml (added the {$modules} testsuite)");
    }

    /**
     * Load the noerd test helpers in the host's `tests/Pest.php`; module tests call them.
     */
    private function ensureTestHelpersLoaded(): void
    {
        $pestPath = base_path('tests/Pest.php');
        $line = '\\Noerd\\Testing\\HelperLoader::load();';

        if (! File::exists($pestPath)) {
            $this->warn('tests/Pest.php not found. Load the noerd test helpers there yourself:');
            $this->line($line);

            return;
        }

        $content = File::get($pestPath);

        if (str_contains($content, 'HelperLoader::load()')) {
            return;
        }

        File::put($pestPath, mb_rtrim($content) . "\n\n" . $line . "\n");
        $this->line('<info>Updated:</info> tests/Pest.php (loads the noerd test helpers)');
    }
}
