<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Noerd\Services\BoostConfigService;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Registers a package's Boost guideline and skills in the host's boost.json; never fails the command.
 */
trait RegistersBoostPackage
{
    protected function registerBoostPackage(string $packageRoot): void
    {
        try {
            $name = $this->boostPackageName($packageRoot);
            $skills = $this->boostSkillNames($packageRoot);

            if ($name === null || (! $this->shipsBoostGuideline($packageRoot) && $skills === [])) {
                return;
            }

            $config = $this->boostConfig();

            if (! $config->exists()) {
                $this->line("<comment>Laravel Boost is not set up (no boost.json): add \"{$name}\" to its packages after php artisan boost:install to render the agent guidelines.</comment>");

                return;
            }

            if (! $config->isValid()) {
                $this->warn('boost.json is not valid JSON; left untouched.');

                return;
            }

            if (! $this->boostPackageInstalled($name)) {
                $this->warn("{$name} is not installed via Composer (vendor/{$name} missing); Boost would drop it from boost.json again.");

                return;
            }

            $added = $config->ensure([$name], $skills);

            if ($added['packages'] !== []) {
                $this->line("<info>Boost package registered:</info> {$name}");
            } else {
                $this->line("<comment>Boost package already registered:</comment> {$name}");
            }

            if ($added['skills'] !== []) {
                $this->line('<info>Boost skills registered:</info> ' . implode(', ', $added['skills']));
            }

            $this->refreshBoostGuidelines(force: $added['packages'] !== [] || $added['skills'] !== []);
        } catch (Throwable $e) {
            $this->warn('Could not register the package in boost.json: ' . $e->getMessage());
        }
    }

    /**
     * Boost keeps only packages it discovers under vendor/, symlinks included.
     */
    protected function boostPackageInstalled(string $name): bool
    {
        return is_dir(base_path('vendor/' . $name));
    }

    protected function boostUpdateAvailable(): bool
    {
        return $this->getApplication()?->has('boost:update') ?? false;
    }

    protected function runBoostUpdate(): void
    {
        $exitCode = $this->call('boost:update', ['--no-interaction' => true]);

        if ($exitCode !== 0) {
            $this->warn('boost:update did not complete; run php artisan boost:update to render the agent guidelines.');
        }
    }

    /**
     * Re-render the agent files once per process unless a new entry was added.
     */
    private function refreshBoostGuidelines(bool $force): void
    {
        if (! $this->boostUpdateAvailable()) {
            $this->line('<comment>Run php artisan boost:update to render the agent guidelines.</comment>');

            return;
        }

        if (! $force && BoostConfigService::wasRefreshedInProcess()) {
            return;
        }

        BoostConfigService::markRefreshedInProcess();
        $this->runBoostUpdate();
    }

    private function boostConfig(): BoostConfigService
    {
        return BoostConfigService::forProject();
    }

    private function boostPackageName(string $packageRoot): ?string
    {
        $composerFile = $packageRoot . '/composer.json';

        if (! is_file($composerFile)) {
            return null;
        }

        $composer = json_decode((string) file_get_contents($composerFile), true);
        $name = is_array($composer) ? ($composer['name'] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function shipsBoostGuideline(string $packageRoot): bool
    {
        return is_file($packageRoot . '/resources/boost/guidelines/core.blade.php');
    }

    /**
     * The names of the skills Boost discovers; it drops any other as stale.
     *
     * @return string[]
     */
    private function boostSkillNames(string $packageRoot): array
    {
        $names = [];

        foreach (glob($packageRoot . '/resources/boost/skills/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $file = is_file($dir . '/SKILL.md') ? $dir . '/SKILL.md' : $dir . '/SKILL.blade.php';

            if (! is_file($file)) {
                continue;
            }

            if (preg_match('/^\s*---\s*\n(.*?)\n---\s*\n/s', (string) file_get_contents($file), $matches) !== 1) {
                continue;
            }

            try {
                $frontmatter = Yaml::parse($matches[1]);
            } catch (Throwable) {
                continue;
            }

            $name = is_array($frontmatter) ? ($frontmatter['name'] ?? null) : null;
            $description = is_array($frontmatter) ? ($frontmatter['description'] ?? null) : null;

            if (is_string($name) && $name !== '' && is_string($description) && $description !== '') {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }
}
