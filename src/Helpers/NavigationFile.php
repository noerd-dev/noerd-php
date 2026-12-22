<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Symfony\Component\Yaml\Yaml;

/**
 * Adds entries to the navigation.yml of an app.
 *
 * @internal
 */
final class NavigationFile
{
    public const string ADDED = 'added';

    public const string LISTED = 'listed';

    public const string COMMENTED_OUT = 'commented out';

    public const string UNREADABLE = 'unreadable';

    public const string UNSAFE = 'unsafe';

    /**
     * Without a title the entry goes into the last block, with `$first` to the top of the first one.
     *
     * @param  array{title: string, route: string, icon?: string, access?: string, newRoute?: string}  $entry
     * @return self::*
     */
    public static function add(string $path, array $entry, ?string $blockTitle = null, bool $first = false): string
    {
        $obstacle = self::obstacle($path, $entry);

        if ($obstacle !== null) {
            return $obstacle;
        }

        $source = (string) file_get_contents($path);
        $navigation = Yaml::parse($source) ?? [];
        $blocks = self::blocks($navigation);
        $position = self::position($blocks, $blockTitle, $first);
        $rows = YamlRows::rowsWithList($source, 'blocks');
        $blocksRow = (int) YamlRows::keyRow($rows, 'blocks', 0, count($rows));

        if ($position === null) {
            $block = ['title' => $blockTitle ?? 'Overview', 'entries' => [$entry]];
            $blocks = $first ? [$block, ...$blocks] : [...$blocks, $block];
            $rows = YamlRows::withItemAdded($rows, $blocksRow, $block, $first);
        } else {
            $entries = (array) ($blocks[$position]['entries'] ?? []);
            $blocks[$position]['entries'] = $first ? [$entry, ...$entries] : [...$entries, $entry];
            $rows = YamlRows::withEntryInBlock($rows, $blocksRow, $position, $entry, $first);
        }

        return YamlRows::write($path, $rows, [...$navigation, 'blocks' => $blocks]) ? self::ADDED : self::UNSAFE;
    }

    /**
     * Why the entry is not to be added, null when it is.
     *
     * @param  array{route: string}  $entry
     * @return self::LISTED|self::COMMENTED_OUT|self::UNREADABLE|null
     */
    public static function obstacle(string $path, array $entry): ?string
    {
        $source = (string) file_get_contents($path);

        if (! YamlRows::parsesAsMap($source)) {
            return self::UNREADABLE;
        }

        return match (true) {
            self::lists(self::blocks(Yaml::parse($source) ?? []), $entry['route']) => self::LISTED,
            YamlRows::mentions($source, $entry, 'route') => self::COMMENTED_OUT,
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $navigation
     * @return list<mixed>
     */
    private static function blocks(array $navigation): array
    {
        return array_values(is_array($navigation['blocks'] ?? null) ? $navigation['blocks'] : []);
    }

    /**
     * @param  list<mixed>  $blocks
     */
    private static function lists(array $blocks, string $route): bool
    {
        return array_any(
            $blocks,
            fn(mixed $block): bool => is_array($block) && array_any(
                (array) ($block['entries'] ?? []),
                fn(mixed $entry): bool => is_array($entry) && ($entry['route'] ?? null) === $route,
            ),
        );
    }

    /**
     * A block with a `source:` lists its entries itself, so it takes none.
     *
     * @param  list<mixed>  $blocks
     */
    private static function position(array $blocks, ?string $title, bool $first): ?int
    {
        $matching = array_keys(array_filter(
            $blocks,
            fn(mixed $block): bool => is_array($block) && ($title === null ? ! isset($block['source']) : ($block['title'] ?? null) === $title),
        ));

        return $first || $title !== null ? array_first($matching) : array_last($matching);
    }
}
