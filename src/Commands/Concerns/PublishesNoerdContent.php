<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Facades\File;
use Noerd\Helpers\AppConfigFolders;
use Noerd\Helpers\AppConfigsPath;
use Throwable;

/**
 * The publishing steps install and update share: setup configs, package config and assets.
 */
trait PublishesNoerdContent
{
    use GuardsPublishTargets;
    use PublishesConfigDirectory;

    use RegistersBoostPackage;
    use RestoresPromptMode;
    use RunsNpmBuild;
    /**
     * Config maps whose keys the host chooses, compared as one value.
     *
     * @var list<string>
     */
    private const CONFIG_VALUE_MAPS = ['brand.presets', 'brand.overrides'];

    /**
     * Publish everything the package ships into the host; false when the setup configs failed.
     */
    protected function publishNoerdContent(): bool
    {
        if (! $this->publishSetupAppConfigs()) {
            return false;
        }

        $this->publishProfileAppConfigs();

        AppConfigFolders::ensureForApp(AppConfigsPath::absolute('setup'));

        $this->publishNoerdConfig();
        $this->publishNoerdAssets();
        $this->registerNoerdBoostPackage();

        return true;
    }

    /**
     * Publish the setup app's YAML quietly; the navigation only when it is missing.
     */
    protected function publishSetupAppConfigs(): bool
    {
        $sourceDir = $this->getModuleRoot() . '/app-configs/setup';

        if (! File::isDirectory($sourceDir)) {
            $this->error("Source directory not found: {$sourceDir}");

            return false;
        }

        $this->displayPublishSummary($this->publishConfigDirectory($sourceDir, AppConfigsPath::absolute('setup'), quiet: true, except: ['navigation.yml']));
        $this->publishHostNavigation('setup');

        return true;
    }

    protected function registerNoerdBoostPackage(): void
    {
        $this->registerBoostPackage($this->getModuleRoot());
    }

    /**
     * Subclasses and test fixtures redefine the signature, so the option may be missing.
     */
    protected function boolOption(string $name): bool
    {
        return $this->input->hasOption($name) && (bool) $this->option($name);
    }

    /**
     * Only console commands may publish assets; a web request must never write to public/.
     */
    protected function publishNoerdAssets(): void
    {
        if (! $this->publishTargetsCurrentInstallation('noerd-assets')) {
            $this->warn('Skipping the noerd asset publish: it would write outside this installation.');

            return;
        }

        $this->call('vendor:publish', [
            '--tag' => 'noerd-assets',
            '--force' => true,
            '--no-interaction' => true,
        ]);
    }


    protected function publishNoerdConfig(): void
    {
        $targetPath = base_path('config/noerd.php');

        $sourcePath = $this->getModuleRoot() . '/config/noerd.php';

        if (! File::exists($sourcePath)) {
            $this->warn("Source config not found: {$sourcePath}");

            return;
        }

        if (File::exists($targetPath)) {
            $this->refreshExistingNoerdConfig($sourcePath, $targetPath);

            return;
        }

        if (File::copy($sourcePath, $targetPath)) {
            $this->line('<info>Published config/noerd.php successfully.</info>');
        } else {
            $this->warn('Failed to publish config/noerd.php');
        }
    }

    /**
     * The dot paths of $from that $other lacks; lists and host-keyed maps count as values.
     *
     * @param  array<mixed>  $from
     * @param  array<mixed>  $other
     * @return list<string>
     */
    private static function configKeyDiff(array $from, array $other, string $prefix = ''): array
    {
        $diff = [];

        foreach ($from as $key => $value) {
            $path = $prefix . $key;

            if (! array_key_exists($key, $other)) {
                $diff[] = $path;

                continue;
            }

            if (is_array($value) && is_array($other[$key]) && ! array_is_list($value) && ! array_is_list($other[$key])
                && ! in_array($path, self::CONFIG_VALUE_MAPS, true)) {
                $diff = [...$diff, ...self::configKeyDiff($value, $other[$key], $path . '.')];
            }
        }

        return $diff;
    }

    /**
     * Publish the profile area's YAML; the navigation only when it is missing.
     */
    private function publishProfileAppConfigs(): void
    {
        $sourceDir = $this->getModuleRoot() . '/app-configs/profile';

        if (File::isDirectory($sourceDir)) {
            $this->publishConfigDirectory($sourceDir, AppConfigsPath::absolute('profile'), quiet: true, keepExisting: true, except: ['navigation.yml']);
            $this->publishHostNavigation('profile');
        }
    }

    /**
     * The navigation belongs to the host once published: copy it only when missing or with --reset-navigation.
     */
    private function publishHostNavigation(string $folder): void
    {
        $source = $this->getModuleRoot() . "/app-configs/{$folder}/navigation.yml";
        $target = AppConfigsPath::absolute("{$folder}/navigation.yml");

        if (! File::exists($source)) {
            return;
        }

        if (File::exists($target) && ! $this->boolOption('reset-navigation')) {
            $this->line("<comment>Kept:</comment> {$folder}/navigation.yml (replace it with php artisan noerd:update --reset-navigation)");

            return;
        }

        File::ensureDirectoryExists(dirname($target));
        File::copy($source, $target);
        $this->line("<info>Published app-configs/{$folder}/navigation.yml.</info>");
    }

    /**
     * Report missing and obsolete keys of the host's config/noerd.php, which is never overwritten.
     */
    private function refreshExistingNoerdConfig(string $sourcePath, string $targetPath): void
    {
        try {
            $stub = require $sourcePath;
            $current = require $targetPath;
        } catch (Throwable) {
            $this->line('<comment>config/noerd.php cannot be evaluated — left untouched.</comment>');

            return;
        }

        if (! is_array($stub) || ! is_array($current)) {
            $this->line('<comment>config/noerd.php does not return an array — left untouched.</comment>');

            return;
        }

        $missing = self::configKeyDiff($stub, $current);
        $obsolete = self::configKeyDiff($current, $stub);

        if ($missing === [] && $obsolete === []) {
            $this->line('<comment>config/noerd.php already exists and declares every key — left untouched.</comment>');

            return;
        }

        if ($missing !== []) {
            $this->warn('config/noerd.php is missing new keys: ' . implode(', ', $missing));
        }

        if ($obsolete !== []) {
            $this->warn('config/noerd.php declares keys the package does not read: ' . implode(', ', $obsolete));
        }

        $this->line('<comment>config/noerd.php is never overwritten. Carry the changes over by hand (see config/noerd.php of the package).</comment>');
    }

}
