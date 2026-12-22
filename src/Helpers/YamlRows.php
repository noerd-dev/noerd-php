<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Edits a YAML file as rows of text, so its comments stay.
 *
 * @internal
 */
final class YamlRows
{
    /**
     * Whether the source already holds the entry, matched by the first of the keys it carries.
     *
     * @param  array<string, mixed>  $entry
     * @param  string|list<string>  $matchKeys
     */
    public static function mentions(string $source, array $entry, string|array $matchKeys): bool
    {
        $key = collect((array) $matchKeys)->first(fn(string $matchKey): bool => isset($entry[$matchKey])) ?? 'key';
        $value = $entry[$key] ?? null;

        if (! is_string($value) || $value === '') {
            return false;
        }

        return preg_match('/^[ \t#-]*' . preg_quote($key, '/') . ':\s*[\'"]?' . preg_quote($value, '/') . '[\'"]?\s*$/m', $source) === 1;
    }

    public static function parsesAsMap(string $source): bool
    {
        try {
            $parsed = Yaml::parse($source);
        } catch (Throwable) {
            return false;
        }

        return $parsed === null || is_array($parsed);
    }

    /**
     * Render a map as block-style YAML lines.
     *
     * @param  array<string, mixed>  $map
     * @return list<string>
     */
    public static function yamlBlock(array $map, string $first, string $indent): array
    {
        $lines = [];

        foreach ($map as $key => $value) {
            $prefix = $lines === [] ? $first : $indent;

            if (is_array($value) && $value !== [] && array_is_list($value)) {
                $lines[] = $prefix . $key . ':';

                foreach ($value as $item) {
                    $lines = [...$lines, ...(is_array($item) ? self::yamlBlock($item, "{$indent}  - ", "{$indent}    ") : ["{$indent}  - " . self::yamlScalar($item)])];
                }
            } elseif (is_array($value) && $value !== []) {
                $lines[] = $prefix . $key . ':';
                $lines = [...$lines, ...self::yamlBlock($value, $indent . '  ', $indent . '  ')];
            } else {
                $lines[] = $prefix . $key . ': ' . self::yamlScalar($value);
            }
        }

        return $lines;
    }

    /**
     * The rows of a file whose top level holds the list, added when it is missing.
     *
     * @return list<string>
     */
    public static function rowsWithList(string $source, string $key): array
    {
        $rows = mb_trim($source) === '' ? [] : explode("\n", mb_rtrim($source, "\n"));

        return self::keyRow($rows, $key, 0, count($rows)) === null ? [...$rows, "{$key}:"] : $rows;
    }

    /**
     * The row of a key of the map that starts at a row, also behind the dash of a list item.
     *
     * @param  list<string>  $rows
     */
    public static function keyRow(array $rows, string $key, int $from, int $until): ?int
    {
        $column = null;

        for ($index = $from; $index < $until; $index++) {
            if (preg_match('/^((?: *- +)| *)([^\s#-].*)$/', $rows[$index], $match) !== 1) {
                continue;
            }

            $column ??= mb_strlen($match[1]);

            if (mb_strlen($match[1]) === $column && preg_match('/^' . preg_quote($key, '/') . ':(\s|$)/', $match[2]) === 1) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $rows
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    public static function withItemAdded(array $rows, int $keyRow, array $item, bool $first = false): array
    {
        $rows[$keyRow] = (string) preg_replace('/:\s+(?:\{\s*\}|\[\s*\]|null|~)(\s+#.*)?\s*$/', ':$1', $rows[$keyRow]);
        $span = self::listSpan($rows, $keyRow);
        array_splice($rows, $first ? $keyRow + 1 : $span['end'], 0, self::itemRows($rows, $span, $item));

        return $rows;
    }

    /**
     * The comments inside the item stay below it.
     *
     * @param  list<string>  $rows
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    public static function withItemReplaced(array $rows, int $keyRow, int $position, array $item): array
    {
        $span = self::listSpan($rows, $keyRow);

        if (! isset($span['items'][$position])) {
            return $rows;
        }

        $start = $span['items'][$position];
        $isComment = fn(string $row): bool => preg_match('/^\s*(#|$)/', $row) === 1;
        $length = ($span['items'][$position + 1] ?? $span['end']) - $start;

        while ($length > 1 && $isComment($rows[$start + $length - 1])) {
            $length--;
        }

        $comments = array_values(array_filter(array_slice($rows, $start, $length), $isComment));
        array_splice($rows, $start, $length, [...self::itemRows($rows, $span, $item), ...$comments]);

        return $rows;
    }

    /**
     * @param  list<string>  $rows
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    public static function withEntryInBlock(array $rows, int $blocksRow, int $position, array $entry, bool $first = false): array
    {
        $span = self::listSpan($rows, $blocksRow);
        $start = $span['items'][$position] ?? null;

        if ($start === null) {
            return $rows;
        }

        $end = $span['items'][$position + 1] ?? $span['end'];
        $entriesRow = self::keyRow($rows, 'entries', $start, $end);

        if ($entriesRow === null) {
            $titleRow = (int) self::keyRow($rows, 'title', $start, $end);
            $entriesRow = $end;

            while (preg_match('/^\s*(#|$)/', $rows[$entriesRow - 1]) === 1) {
                $entriesRow--;
            }

            array_splice($rows, $entriesRow, 0, [str_repeat(' ', strcspn($rows[$titleRow], 'abcdefghijklmnopqrstuvwxyz')) . 'entries:']);
        }

        return self::withItemAdded($rows, $entriesRow, $entry, $first);
    }

    /**
     * Write the rows only when they parse to exactly what was meant.
     *
     * @param  list<string>  $rows
     * @param  array<string, mixed>  $expected
     */
    public static function write(string $path, array $rows, array $expected): bool
    {
        $result = implode("\n", $rows) . "\n";

        return self::parsesAsMap($result) && Yaml::parse($result) === $expected && file_put_contents($path, $result) !== false;
    }

    /**
     * Render a scalar as plain YAML, quoted only when needed.
     */
    private static function yamlScalar(mixed $value): string
    {
        if (is_string($value) && $value !== '' && ! str_contains($value, "\n")) {
            try {
                if (Yaml::parse($value) === $value) {
                    return $value;
                }
            } catch (Throwable) {
            }
        }

        return mb_trim(Yaml::dump($value));
    }

    /**
     * Where the items of a list stand: their indentation, their first rows and the row behind the last one.
     *
     * @param  list<string>  $rows
     * @return array{indent: int, items: list<int>, end: int}
     */
    private static function listSpan(array $rows, int $keyRow): array
    {
        $keyColumn = strcspn($rows[$keyRow], 'abcdefghijklmnopqrstuvwxyz');
        $indent = null;
        $items = [];
        $end = $keyRow + 1;

        for ($index = $keyRow + 1; $index < count($rows); $index++) {
            $text = mb_ltrim($rows[$index], ' ');
            $column = mb_strlen($rows[$index]) - mb_strlen($text);

            if ($text === '' || (str_starts_with($text, '#') && $column < ($indent ?? $keyColumn + 1))) {
                continue;
            }

            if (! str_starts_with($text, '#')) {
                $isItem = preg_match('/^-(\s|$)/', $text) === 1 && $column === ($indent ?? max($column, $keyColumn));

                if (! $isItem && ($indent === null || $column <= $indent)) {
                    break;
                }

                if ($isItem) {
                    $indent = $column;
                    $items[] = $index;
                }
            }

            $end = $index + 1;
        }

        return ['indent' => $indent ?? $keyColumn + 2, 'items' => $items, 'end' => $end];
    }

    /**
     * An item written like the ones beside it: behind the dash, or below a dash of its own.
     *
     * @param  list<string>  $rows
     * @param  array{indent: int, items: list<int>, end: int}  $span
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private static function itemRows(array $rows, array $span, array $item): array
    {
        $indent = str_repeat(' ', $span['indent']);
        $bare = $span['items'] !== [] && mb_trim($rows[$span['items'][0]]) === '-';

        return $bare
            ? ["{$indent}-", ...self::yamlBlock($item, "{$indent}  ", "{$indent}  ")]
            : self::yamlBlock($item, "{$indent}- ", "{$indent}  ");
    }
}
