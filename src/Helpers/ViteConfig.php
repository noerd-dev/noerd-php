<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * Adds noerd's imports, entries and plugins to a host's Vite config without removing anything of the host.
 *
 * @internal
 */
final class ViteConfig
{
    private const PLACEHOLDER = "\x1A";

    public static function buildsNoerd(string $config): bool
    {
        return self::patch($config) === $config;
    }

    /**
     * The plugins noerd needs: React's, Tailwind's and its own.
     *
     * @return array<string, array{import: string, call: string}>
     */
    public static function plugins(): array
    {
        return [
            'react' => ['import' => '@vitejs/plugin-react', 'call' => 'react()'],
            'tailwindcss' => ['import' => '@tailwindcss/vite', 'call' => 'tailwindcss()'],
            'noerd' => ['import' => HostFrontend::PACKAGE . '/vite', 'call' => 'noerd()'],
        ];
    }

    /**
     * Null when noerd cannot be added safely; non-ASCII characters are held out so offsets count bytes.
     */
    public static function patch(string $config): ?string
    {
        if (str_contains($config, self::PLACEHOLDER) || preg_match('//u', $config) !== 1) {
            return null;
        }

        $held = [];
        $ascii = (string) preg_replace_callback('/[^\x00-\x7F]/u', function (array $match) use (&$held): string {
            $held[] = $match[0];

            return self::PLACEHOLDER;
        }, $config);

        $patched = self::withEntries($ascii);
        $patched = $patched === null ? null : self::withPluginCalls($patched);

        if ($patched === null) {
            return null;
        }

        $patched = self::withImports($patched);
        $next = 0;

        return (string) preg_replace_callback('/' . self::PLACEHOLDER . '/', function () use (&$held, &$next): string {
            return $held[$next++];
        }, $patched);
    }

    private static function withEntries(string $config): ?string
    {
        $laravel = self::callArguments($config, 'laravel');

        if ($laravel === null) {
            return null;
        }

        [$start, $end] = $laravel;
        $arguments = mb_substr($config, $start, $end - $start);
        $missing = array_values(array_filter(HostFrontend::ENTRIES, fn(string $entry): bool => ! str_contains($arguments, $entry)));

        if ($missing === []) {
            return $config;
        }

        $quote = self::quote($config);
        $quoted = array_map(fn(string $entry): string => $quote . $entry . $quote, $missing);

        if (preg_match('/\binput\s*:\s*/', $arguments, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $valueStart = $start + $match[0][1] + mb_strlen($match[0][0]);

        if (($config[$valueStart] ?? '') === '[') {
            $close = self::closing($config, $valueStart);

            return $close === null ? null : self::appendToList($config, $valueStart, $close, $quoted);
        }

        if (preg_match('/\G([\'"`])([^\'"`]*)\1/', $config, $string, 0, $valueStart) === 1) {
            $list = '[' . $string[0] . ', ' . implode(', ', $quoted) . ']';

            return substr_replace($config, $list, $valueStart, mb_strlen($string[0]));
        }

        return null;
    }

    private static function withPluginCalls(string $config): ?string
    {
        if (preg_match('/\bplugins\s*:\s*\[/', $config, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $open = $match[0][1] + mb_strlen($match[0][0]) - 1;
        $close = self::closing($config, $open);

        if ($close === null) {
            return null;
        }

        $plugins = mb_substr($config, $open, $close - $open);
        $missing = [];

        foreach (self::plugins() as $name => $plugin) {
            if (preg_match('/(?<![\w.$])' . $name . '\s*\(/', $plugins) !== 1) {
                $missing[] = $plugin['call'];
            }
        }

        return $missing === [] ? $config : self::appendToList($config, $open, $close, $missing);
    }

    private static function withImports(string $config): string
    {
        $plugins = self::plugins();
        $missing = [];

        foreach ($plugins as $name => $plugin) {
            if (! str_contains($config, $plugin['import'] . "'") && ! str_contains($config, $plugin['import'] . '"')) {
                $missing[] = $name;
            }
        }

        if ($missing === []) {
            return $config;
        }

        $quote = self::quote($config);
        $semicolon = preg_match('/^import\s[^\n]*;\s*$/m', $config) === 1 ? ';' : '';
        $lines = implode('', array_map(
            fn(string $name): string => "import {$name} from {$quote}" . $plugins[$name]['import'] . "{$quote}{$semicolon}\n",
            $missing,
        ));

        if (preg_match_all('/^import\s[^\n]*\n/m', $config, $imports, PREG_OFFSET_CAPTURE) > 0) {
            $last = end($imports[0]);

            return substr_replace($config, $lines, $last[1] + mb_strlen($last[0]), 0);
        }

        return $lines . $config;
    }

    /**
     * @param  list<string>  $items
     */
    private static function appendToList(string $config, int $open, int $close, array $items): string
    {
        $inner = mb_substr($config, $open + 1, $close - $open - 1);
        $content = mb_rtrim($inner);

        if (! str_contains($inner, "\n")) {
            $separator = mb_trim($content) === '' ? '' : (str_ends_with($content, ',') ? ' ' : ', ');

            return substr_replace($config, $content . $separator . implode(', ', $items) . mb_substr($inner, mb_strlen($content)), $open + 1, mb_strlen($inner));
        }

        preg_match('/\n([ \t]*)\S[^\n]*$/', $content, $indent);
        $lineIndent = $indent[1] ?? '    ';
        $trailingComma = str_ends_with($content, ',');
        $added = implode('', array_map(fn(string $item): string => "\n{$lineIndent}{$item},", $items));
        $replacement = ($trailingComma || mb_trim($content) === '' ? $content : $content . ',') . ($trailingComma ? $added : mb_rtrim($added, ','));

        return substr_replace($config, $replacement . mb_substr($inner, mb_strlen($content)), $open + 1, mb_strlen($inner));
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private static function callArguments(string $config, string $function): ?array
    {
        if (preg_match('/(?<![\w.$])' . $function . '\s*\(/', $config, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $open = $match[0][1] + mb_strlen($match[0][0]) - 1;
        $close = self::closing($config, $open);

        return $close === null ? null : [$open, $close];
    }

    private static function closing(string $source, int $open): ?int
    {
        $depth = 0;
        $length = mb_strlen($source);

        for ($i = $open; $i < $length; $i++) {
            $char = $source[$i];

            if ($char === '\'' || $char === '"' || $char === '`') {
                $end = $i + 1;
                while ($end < $length && $source[$end] !== $char) {
                    $end += $source[$end] === '\\' ? 2 : 1;
                }
                $i = $end;

                continue;
            }

            if ($char === '/' && ($source[$i + 1] ?? '') === '/') {
                $newline = mb_strpos($source, "\n", $i);
                $i = $newline === false ? $length : $newline;

                continue;
            }

            if ($char === '/' && ($source[$i + 1] ?? '') === '*') {
                $end = mb_strpos($source, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;

                continue;
            }

            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private static function quote(string $config): string
    {
        return preg_match('/^import\s[^\n]*from\s+"/m', $config) === 1 ? '"' : '\'';
    }
}
