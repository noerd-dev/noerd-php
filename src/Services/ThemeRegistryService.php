<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Data\ThemeDefinition;
use Symfony\Component\Yaml\Yaml;

/**
 * Discovers and resolves form themes; the highest-priority theme.yml wins a name.
 */
final class ThemeRegistryService
{
    /** @var array<string, ThemeDefinition> */
    private array $themes = [];

    /** @var array<int, array{path: string, priority: int, order: int}> */
    private array $paths = [];

    private bool $discovered = false;

    /** @var array<string, ThemeDefinition> */
    private array $manifest = [];

    /**
     * Register a directory of theme folders; the project uses 100, the built-ins 0.
     */
    public function registerPath(string $path, int $priority = 50): void
    {
        $this->paths[] = [
            'path' => mb_rtrim($path, '/'),
            'priority' => $priority,
            'order' => count($this->paths),
        ];

        $this->discovered = false;
    }

    /**
     * Register the themes of a frontend package from its manifest.
     */
    public function registerManifest(string $path): void
    {
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        foreach (is_array($manifest) ? $manifest : [] as $name => $theme) {
            $config = is_string($theme['config'] ?? null) ? Yaml::parse($theme['config']) : [];
            $this->manifest[(string) $name] = ThemeDefinition::fromArray((string) $name, is_array($config) ? $config : []);
        }

        $this->discovered = false;
    }

    /**
     * Unknown names fall back to `default`, so a YAML typo never breaks a page.
     */
    public function get(?string $name): ThemeDefinition
    {
        $this->discover();

        return $this->themes[$name] ?? $this->themes['default'];
    }

    public function has(string $name): bool
    {
        $this->discover();

        return isset($this->themes[$name]);
    }

    public function clearCache(): void
    {
        $this->discovered = false;
    }

    /**
     * @return array<int, string>
     */
    private function orderedRoots(): array
    {
        $paths = $this->paths;
        usort($paths, fn(array $a, array $b): int => [$b['priority'], $a['order']] <=> [$a['priority'], $b['order']]);

        return array_values(array_unique(array_column($paths, 'path')));
    }

    private function discover(): void
    {
        if ($this->discovered) {
            return;
        }
        $this->discovered = true;

        $themes = [];
        $roots = $this->orderedRoots();

        foreach ($roots as $root) {
            if (! is_dir($root)) {
                continue;
            }
            foreach (scandir($root) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || isset($themes[$entry])) {
                    continue;
                }
                $yamlFile = $root . '/' . $entry . '/theme.yml';
                if (is_file($yamlFile)) {
                    $themes[$entry] = ThemeDefinition::fromYamlFile($entry, $yamlFile);
                }
            }
        }

        $themes = array_merge($this->manifest, $themes);

        $themes['default'] ??= new ThemeDefinition('default');

        $this->themes = $themes;
    }
}
