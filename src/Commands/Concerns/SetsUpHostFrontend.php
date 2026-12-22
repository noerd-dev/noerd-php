<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Facades\File;
use Noerd\Helpers\HostFrontend;
use Noerd\Helpers\StubPaths;
use Noerd\Helpers\ViteConfig;

/**
 * Sets up noerd's frontend in the host without overwriting a file.
 */
trait SetsUpHostFrontend
{
    /** @var list<string> */
    private const VITE_CONFIG_FILES = ['vite.config.ts', 'vite.config.js', 'vite.config.mts', 'vite.config.mjs'];

    /**
     * @var list<string>
     */
    protected array $missingFrontendPackages = [];

    protected bool $frontendReady = true;

    protected function setUpHostFrontend(): void
    {
        $this->newLine();

        $this->writeFrontendFile(HostFrontend::SCRIPT, basename(HostFrontend::SCRIPT) . '.stub');
        $this->writeFrontendFile(HostFrontend::STYLE, 'noerd.css.stub');
        $this->writeFrontendFile('package.json', 'package.json.stub');

        $incompatible = $this->incompatibleFrontendPackages();
        $missingViteLines = $this->missingViteConfigLines();

        $this->frontendReady = $incompatible === [] && $missingViteLines === [];

        if ($incompatible !== []) {
            $this->warn('The project uses versions noerd\'s frontend cannot run with:');
            foreach ($incompatible as $package => $declared) {
                $this->warn("  {$package} {$declared} — noerd needs version " . HostFrontend::REQUIRED_MAJORS[$package]);
            }
            $this->warn('Upgrade them, then run: npm install && npm run build');

            return;
        }

        if ($missingViteLines !== []) {
            $this->warn($this->viteConfigFile() . ' does not build noerd\'s frontend yet. Add:');
            foreach ($missingViteLines as $line) {
                $this->line("  {$line}");
            }
            $command = $this->missingFrontendPackages === [] ? 'npm run build' : 'npm install ' . implode(' ', $this->missingFrontendPackages) . ' --save-dev && npm run build';
            $this->line("<comment>Then run: {$command}</comment>");

            return;
        }

        $this->line('<info>The frontend is set up</info> (' . HostFrontend::SCRIPT . ', ' . HostFrontend::STYLE . ').');
    }

    /**
     * `@noerd/react` is looked up as `noerd-react` beside the core.
     */
    protected function localFrontendCheckout(string $package): ?string
    {
        $core = realpath(dirname(__DIR__, 3));

        if (! str_starts_with($package, '@noerd/') || $core === false || str_contains($core, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
            return null;
        }

        $checkout = dirname($core) . '/noerd-' . mb_substr($package, mb_strlen('@noerd/'));
        $manifest = json_decode((string) @file_get_contents($checkout . '/package.json'), true);

        return is_array($manifest) && ($manifest['name'] ?? null) === $package ? $checkout : null;
    }

    /**
     * A core from a local checkout takes the checkouts of noerd's npm packages next to it.
     *
     * @return array<string, string>
     */
    private function frontendNpmPackages(): array
    {
        $packages = HostFrontend::NPM_PACKAGES;

        foreach (array_keys($packages) as $package) {
            $checkout = $this->localFrontendCheckout($package);

            if ($checkout !== null) {
                $packages[$package] = 'file:' . $this->relativeToProject($checkout);
            }
        }

        return $packages;
    }

    private function writeFrontendFile(string $relativePath, string $stub): void
    {
        $path = base_path($relativePath);

        if (File::exists($path)) {
            $this->line("<comment>Exists, left as it is:</comment> {$relativePath}");

            return;
        }

        File::ensureDirectoryExists(dirname($path));
        File::copy(StubPaths::resolve("frontend/{$stub}"), $path);
        $this->line("<info>Created:</info> {$relativePath}");
    }

    /**
     * Collect the missing packages and answer those declared in a lower major version.
     *
     * @return array<string, string> package => declared version
     */
    private function incompatibleFrontendPackages(): array
    {
        $manifest = json_decode((string) File::get(base_path('package.json')), true);
        $declared = is_array($manifest)
            ? [...(array) ($manifest['devDependencies'] ?? []), ...(array) ($manifest['dependencies'] ?? [])]
            : [];

        $this->missingFrontendPackages = [];
        $incompatible = [];

        foreach ($this->frontendNpmPackages() as $package => $version) {
            if (! isset($declared[$package])) {
                $this->missingFrontendPackages[] = "{$package}@{$version}";

                continue;
            }

            $required = HostFrontend::REQUIRED_MAJORS[$package] ?? null;
            $present = $this->majorVersion((string) $declared[$package]);

            if ($required !== null && $present !== null && $present < $required) {
                $incompatible[$package] = (string) $declared[$package];
            }
        }

        return $incompatible;
    }

    private function relativeToProject(string $path): string
    {
        $from = explode('/', mb_trim((string) realpath(base_path()), '/'));
        $to = explode('/', mb_trim((string) realpath($path), '/'));

        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return implode('/', [...array_fill(0, count($from), '..'), ...$to]);
    }

    /**
     * Null for a git or file reference.
     */
    private function majorVersion(string $version): ?int
    {
        return preg_match('/^\s*[\^~>=v]*\s*(\d+)/', $version, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * What the host's Vite config still needs when it cannot be added to the file.
     *
     * @return list<string>
     */
    private function missingViteConfigLines(): array
    {
        $file = $this->viteConfigFile();

        if ($file === null) {
            $this->writeFrontendFile('vite.config.ts', 'vite.config.ts.stub');

            return [];
        }

        $config = File::get(base_path($file));

        if (ViteConfig::buildsNoerd($config)) {
            return [];
        }

        $patched = ViteConfig::patch($config);

        if ($patched !== null) {
            File::put(base_path($file), $patched);
            $this->line("<info>Updated:</info> {$file} (noerd's entries and the React and noerd plugins added)");

            return [];
        }

        $missing = [];

        foreach (ViteConfig::plugins() as $name => $plugin) {
            if (! str_contains($config, $plugin['import'])) {
                $missing[] = "import {$name} from '{$plugin['import']}'";
            }
        }

        $entries = array_values(array_filter(HostFrontend::ENTRIES, fn(string $entry): bool => ! str_contains($config, $entry)));

        if ($entries !== []) {
            $missing[] = "laravel({ input: [..., '" . implode("', '", $entries) . "'] })";
        }

        if ($missing !== []) {
            $missing[] = 'plugins: [laravel(...), ' . implode(', ', array_column(ViteConfig::plugins(), 'call')) . ']';
        }

        return $missing;
    }

    private function viteConfigFile(): ?string
    {
        foreach (self::VITE_CONFIG_FILES as $file) {
            if (File::exists(base_path($file))) {
                return $file;
            }
        }

        return null;
    }
}
