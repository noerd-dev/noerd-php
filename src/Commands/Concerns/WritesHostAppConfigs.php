<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Arr;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\NavigationFile;
use Noerd\Helpers\YamlRows;
use Symfony\Component\Yaml\Yaml;

/**
 * Idempotent writers for the host YAML files a module adds entries to.
 */
trait WritesHostAppConfigs
{
    /**
     * Ensure a button exists in app-configs/quick-menu.yml; the apps of an existing one are merged.
     * A button the project commented out (`# - key: …`) stays out.
     *
     * @param  array{key: string, apps?: string[], policy?: string, actions?: list<array{resource: string, action: string}>}  $button
     */
    protected function ensureQuickMenuButton(array $button): void
    {
        $configPath = AppConfigsPath::absolute('quick-menu.yml');

        $source = file_exists($configPath) ? (string) file_get_contents($configPath) : '';
        $config = Yaml::parse($source) ?? [];
        $buttons = $config['buttons'] ?? [];

        if (! array_any((array) $buttons, fn(mixed $existing): bool => ($existing['key'] ?? null) === $button['key'])
            && YamlRows::mentions($source, $button, 'key')) {
            $this->line("<comment>Quick-menu button {$button['key']} is commented out; left out.</comment>");

            return;
        }

        $index = array_find_key((array) $buttons, fn(mixed $existing): bool => ($existing['key'] ?? null) === $button['key']);

        if ($index !== null) {
            $apps = array_values(array_unique(array_map('strval', [...(array) ($buttons[$index]['apps'] ?? []), ...(array) ($button['apps'] ?? [])])));
            $button = $apps === [] ? $button : [...$button, 'apps' => $apps];

            if (self::sameInAnyOrder($buttons[$index], $button)) {
                $this->line('<comment>Quick-menu already contains the button.</comment>');

                return;
            }

            $buttons[$index] = $button;
        } else {
            $buttons = [$button, ...(array) $buttons];
        }

        $rows = YamlRows::rowsWithList($source, 'buttons');
        $keyRow = YamlRows::keyRow($rows, 'buttons', 0, count($rows));
        $rows = match (true) {
            $keyRow === null => $rows,
            $index !== null => YamlRows::withItemReplaced($rows, $keyRow, $index, $button),
            default => YamlRows::withItemAdded($rows, $keyRow, $button, first: true),
        };

        if (is_dir(dirname($configPath)) || mkdir(dirname($configPath), 0755, true)) {
            YamlRows::write($configPath, $rows, [...$config, 'buttons' => $buttons])
                ? $this->line('<info>Quick-menu config updated: app-configs/quick-menu.yml</info>')
                : $this->warn("{$configPath} is written in a way that cannot be edited safely; add the button by hand.");
        }
    }

    /**
     * Ensure an entry exists in a block of the project's setup navigation, matched by its route.
     * An entry the project commented out (`#  route: …`) stays out.
     *
     * @param  array{title: string, route: string, icon?: string, access?: string, newRoute?: string}  $entry
     */
    protected function ensureSetupNavigation(string $blockTitle, array $entry): void
    {
        $this->ensureHostNavigationEntry('setup', 'Setup', $blockTitle, $entry);
    }

    /**
     * Ensure an entry exists in a block of the project's profile navigation.
     *
     * @param  array{title: string, route: string, icon?: string, newRoute?: string}  $entry
     */
    protected function ensureProfileNavigation(string $blockTitle, array $entry): void
    {
        $this->ensureHostNavigationEntry('profile', 'Profile', $blockTitle, $entry);
    }

    /**
     * Ensure an entry exists in a block of another app's project navigation.
     *
     * @param  array{title: string, route: string, icon?: string, access?: string, newRoute?: string}  $entry
     */
    protected function ensureAppNavigation(string $app, string $blockTitle, array $entry): void
    {
        $this->ensureHostNavigationEntry($app, $app, $blockTitle, $entry);
    }

    /**
     * Ensure relation tiles stand in every project copy of a detail YAML.
     *
     * @param  list<array<string, mixed>&array{key: string}>  $tiles
     */
    protected function ensureDetailRelations(string $detail, array $tiles): void
    {
        $this->ensureYamlEntries("details/{$detail}", 'relations', 'key', $tiles);
    }

    /**
     * Ensure buttons stand in the actions of a project detail YAML, matched by the step they name
     * (`action:`, `dialog:` or `lookup:`).
     *
     * @param  list<array<string, mixed>>  $actions
     */
    protected function ensureDetailActions(string $detail, array $actions): void
    {
        $this->ensureYamlEntries("details/{$detail}", 'actions', ['action', 'dialog', 'lookup'], $actions);
    }

    /**
     * Ensure tabs stand in the tabs of a project detail YAML, matched by their label.
     *
     * @param  list<array{number: int, label: string}>  $tabs
     */
    protected function ensureDetailTabs(string $detail, array $tabs): void
    {
        $this->ensureYamlEntries("details/{$detail}", 'tabs', 'label', $tabs);
    }

    /**
     * Ensure fields stand in the fields of a project detail YAML.
     *
     * @param  list<array<string, mixed>&array{field: string}>  $fields
     */
    protected function ensureDetailFields(string $detail, array $fields): void
    {
        $this->ensureYamlEntries("details/{$detail}", 'fields', 'field', $fields);
    }

    /**
     * Ensure columns stand in the columns of a project list YAML.
     *
     * @param  list<array<string, mixed>&array{field: string}>  $columns
     */
    protected function ensureListColumns(string $list, array $columns): void
    {
        $this->ensureYamlEntries("lists/{$list}", 'columns', 'field', $columns);
    }

    /**
     * The rows of a block, commented out or not.
     */
    private static function blockSource(string $source, string $block): string
    {
        $rows = [];
        $inBlock = false;

        foreach (explode("\n", $source) as $row) {
            if (preg_match('/^(?:([\w-]+)|# ?(relations|actions|tabs|fields|columns)):/', $row, $match) === 1) {
                $inBlock = ($match[2] ?? $match[1]) === $block;
            } elseif ($inBlock) {
                $rows[] = $row;
            }
        }

        return implode("\n", $rows);
    }

    /**
     * Add the lines at the end of the block, creating the block when missing.
     *
     * @param  list<string>  $lines
     */
    private static function withBlockLines(string $source, string $block, array $lines, string $itemIndent = '  '): string
    {
        $rows = explode("\n", mb_rtrim($source, "\n"));
        $start = null;

        foreach ($rows as $index => $row) {
            if (preg_match('/^' . preg_quote($block, '/') . ':\s*(#.*)?$/', $row) === 1) {
                $start = $index;
                break;
            }
        }

        if ($start !== null) {
            $end = $start;
            for ($index = $start + 1; $index < count($rows); $index++) {
                if ($rows[$index] === '' || preg_match('/^(\s|-(\s|$))/', $rows[$index]) === 1) {
                    $end = $rows[$index] === '' ? $end : $index;

                    continue;
                }
                break;
            }

            array_splice($rows, self::insertionRow($rows, $block, $start, $end, $itemIndent), 0, $lines);

            return implode("\n", $rows) . "\n";
        }

        $order = ['relations', 'actions', 'tabs', 'fields', 'columns'];
        $after = array_slice($order, ((int) array_search($block, $order, true)) + 1);

        foreach ($rows as $index => $row) {
            if ($after !== [] && preg_match('/^(' . implode('|', $after) . '):/', $row) === 1) {
                array_splice($rows, $index, 0, ["{$block}:", ...$lines]);

                return implode("\n", $rows) . "\n";
            }
        }

        return implode("\n", [...$rows, "{$block}:", ...$lines]) . "\n";
    }

    /**
     * The indentation of the items of a block: the one of its first item, else two spaces.
     */
    private static function itemIndent(string $source, string $block): string
    {
        $pattern = '/^' . preg_quote($block, '/') . ':\s*(#.*)?\n(?:[ \t]*(?:#.*)?\n)*( *)-(\s|$)/m';

        return preg_match($pattern, $source, $match) === 1 ? $match[2] : '  ';
    }

    /**
     * Where new lines go in a block; in columns before the row menu.
     *
     * @param  list<string>  $rows
     */
    private static function insertionRow(array $rows, string $block, int $start, int $end, string $itemIndent): int
    {
        if ($block === 'columns') {
            for ($index = $start + 1; $index <= $end; $index++) {
                if (preg_match('/^' . $itemIndent . '- field:\s*[\'"]?action[\'"]?\s*$/', $rows[$index]) === 1) {
                    return $index;
                }
            }
        }

        return $end + 1;
    }

    /**
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    private static function sameInAnyOrder(array $first, array $second): bool
    {
        return Arr::sortRecursive($first) === Arr::sortRecursive($second);
    }

    /**
     * Add entries to every project copy of a YAML file, edited as text to keep its comments.
     *
     * An entry whose match key is present, even commented out, is not added again.
     *
     * @param  string|list<string>  $matchKey
     * @param  list<array<string, mixed>>  $entries
     */
    private function ensureYamlEntries(string $file, string $block, string|array $matchKey, array $entries): void
    {
        $paths = glob(AppConfigsPath::absolute("*/{$file}.yml")) ?: [];

        if ($paths === []) {
            $this->warn("app-configs/*/{$file}.yml not found; its {$block} were not added.");

            return;
        }

        foreach ($paths as $path) {
            $source = (string) file_get_contents($path);
            $missing = array_values(array_filter($entries, fn(array $entry): bool => ! YamlRows::mentions(self::blockSource($source, $block), $entry, $matchKey)));

            if ($missing === []) {
                continue;
            }

            if (! YamlRows::parsesAsMap($source)) {
                $this->warn("{$path} does not parse; its {$block} were not added.");

                continue;
            }

            $itemIndent = self::itemIndent($source, $block);
            $lines = [];
            foreach ($missing as $entry) {
                $lines = [...$lines, ...YamlRows::yamlBlock($entry, "{$itemIndent}- ", "{$itemIndent}  ")];
            }

            $result = self::withBlockLines($source, $block, $lines, $itemIndent);

            if (! YamlRows::parsesAsMap($result) || ! is_array(Yaml::parse($result)[$block] ?? null)) {
                $this->warn("{$path} would no longer parse with the new {$block}; they were not added.");

                continue;
            }

            file_put_contents($path, $result);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function ensureHostNavigationEntry(string $folder, string $label, string $blockTitle, array $entry): void
    {
        $configPath = AppConfigsPath::absolute("{$folder}/navigation.yml");

        if (! file_exists($configPath)) {
            $this->warn("app-configs/{$folder}/navigation.yml not found; navigation entry was not added.");

            return;
        }

        $path = "app-configs/{$folder}/navigation.yml";

        match (NavigationFile::add($configPath, $entry, $blockTitle)) {
            NavigationFile::ADDED => $this->line("<info>{$label} navigation updated: {$blockTitle} → {$entry['title']}</info>"),
            NavigationFile::LISTED => $this->line("<comment>{$label} navigation already contains:</comment> {$entry['title']}"),
            NavigationFile::COMMENTED_OUT => $this->line("<comment>{$label} navigation entry {$entry['title']} is commented out; left out.</comment>"),
            NavigationFile::UNREADABLE => $this->warn("{$path} cannot be read as a navigation; navigation entry was not added."),
            NavigationFile::UNSAFE => $this->warn("{$path} is written in a way that cannot be edited safely; add the entry by hand."),
        };
    }
}
