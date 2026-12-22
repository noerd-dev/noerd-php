<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Facades\File;

/**
 * @internal
 */
final class EnvExample
{
    /**
     * The default is the literal the env() call names, empty for anything else.
     *
     * @return array<string, string>
     */
    public static function variables(string $configPath, string $prefix): array
    {
        $tokens = array_values(array_filter(
            token_get_all(File::get($configPath)),
            static fn(array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        $variables = [];

        foreach ($tokens as $index => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || mb_strtolower($token[1]) !== 'env' || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }

            $name = $tokens[$index + 2] ?? null;

            if (! is_array($name) || $name[0] !== T_CONSTANT_ENCAPSED_STRING || ! str_starts_with(self::unquote($name[1]), $prefix)) {
                continue;
            }

            $hasLiteralDefault = ($tokens[$index + 3] ?? null) === ',' && ($tokens[$index + 5] ?? null) === ')';
            $variables[self::unquote($name[1])] ??= $hasLiteralDefault ? self::literal($tokens[$index + 4]) : '';
        }

        return $variables;
    }

    /**
     * Append the variables the file does not name yet, set or commented out.
     *
     * @param  array<string, string>  $variables
     * @return list<string>
     */
    public static function addMissing(string $path, array $variables, string $heading): array
    {
        $contents = File::exists($path) ? File::get($path) : '';

        $missing = array_values(array_filter(
            array_keys($variables),
            static fn(string $name): bool => preg_match('/^\s*#?\s*' . preg_quote($name, '/') . '\s*=/m', $contents) !== 1,
        ));

        if ($missing === []) {
            return [];
        }

        $separator = match (true) {
            $contents === '' => '',
            str_ends_with($contents, "\n") => "\n",
            default => "\n\n",
        };

        $lines = array_map(static fn(string $name): string => $name . '=' . self::value($variables[$name]), $missing);

        File::put($path, $contents . $separator . "# {$heading}\n" . implode("\n", $lines) . "\n");

        return $missing;
    }

    /** @param array{0: int, 1: string, 2: int}|string $token */
    private static function literal(array|string $token): string
    {
        if (! is_array($token)) {
            return '';
        }

        return match (true) {
            $token[0] === T_CONSTANT_ENCAPSED_STRING => self::unquote($token[1]),
            $token[0] === T_LNUMBER, $token[0] === T_DNUMBER => $token[1],
            $token[0] === T_STRING && in_array(mb_strtolower($token[1]), ['true', 'false'], true) => mb_strtolower($token[1]),
            default => '',
        };
    }

    private static function unquote(string $literal): string
    {
        $inner = mb_substr($literal, 1, -1);

        return $literal[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $inner) : stripcslashes($inner);
    }

    private static function value(string $value): string
    {
        return preg_match('/[\s#"\'\\\\]/', $value) === 1 ? '"' . addcslashes($value, '"\\') . '"' : $value;
    }
}
