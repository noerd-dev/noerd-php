<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Noerd\Helpers\ModulesPath;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Lints `withoutGlobalScopes()` and `withoutGlobalScope(TenantScope::class)` out of the PHP of the application and its modules.
 *
 * @internal
 */
final class GlobalScopeBypassLinter
{
    public const MESSAGE = '`withoutGlobalScopes()` lifts every global scope — the tenant filter, soft deletes and the read guard: '
        . 'name the tenant with `ofTenant($id)`, cross tenants with `acrossTenants()`, or open one with `TenantContextService::run()` / `system()`.';

    public const TENANT_SCOPE_MESSAGE = '`withoutGlobalScope(TenantScope::class)` lifts the tenant filter: '
        . 'name the tenant with `ofTenant($id)`, cross tenants with `acrossTenants()`, or open one with `TenantContextService::run()` / `system()`.';

    /**
     * The calls that lift the tenant filter, by line: the message for each.
     *
     * @return array<int, string>
     */
    public static function calls(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            fn(mixed $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $calls = [];

        foreach ($tokens as $index => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || ! in_array($token[1], ['withoutGlobalScopes', 'withoutGlobalScope'], true)) {
                continue;
            }

            $previous = $tokens[$index - 1] ?? null;

            if (! is_array($previous) || ! in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                continue;
            }

            if ($token[1] === 'withoutGlobalScopes') {
                $calls[$token[2]] ??= self::MESSAGE;
            } elseif (self::namesTenantScope($tokens, $index + 1)) {
                $calls[$token[2]] ??= self::TENANT_SCOPE_MESSAGE;
            }
        }

        return $calls;
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        $issues = [];

        foreach ($this->directories() as $directory) {
            foreach ($this->files($directory) as $file) {
                foreach (self::calls((string) file_get_contents($file)) as $line => $message) {
                    $issues[] = ['file' => $file, 'location' => "line {$line}", 'severity' => ConfigLinter::ERROR, 'message' => $message];
                }
            }
        }

        return $issues;
    }

    /**
     * Whether the argument of the call at `$open` is `TenantScope::class`, short or qualified.
     *
     * @param  list<mixed>  $tokens
     */
    private static function namesTenantScope(array $tokens, int $open): bool
    {
        $name = $tokens[$open + 1] ?? null;
        $operator = $tokens[$open + 2] ?? null;
        $class = $tokens[$open + 3] ?? null;

        return ($tokens[$open] ?? null) === '('
            && is_array($name) && in_array($name[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && (string) preg_replace('/^.*\\\\/', '', $name[1]) === 'TenantScope'
            && is_array($operator) && $operator[0] === T_DOUBLE_COLON
            && is_array($class) && mb_strtolower($class[1]) === 'class';
    }

    /**
     * The application and every local module, without the core.
     *
     * @return list<string>
     */
    private function directories(): array
    {
        $core = realpath(dirname(__DIR__));
        $directories = is_dir(app_path()) ? [app_path()] : [];

        foreach (glob(ModulesPath::absolute('*/src'), GLOB_ONLYDIR) ?: [] as $directory) {
            if (realpath($directory) !== $core) {
                $directories[] = $directory;
            }
        }

        return $directories;
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
