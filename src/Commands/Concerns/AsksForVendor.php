<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Str;

use function Laravel\Prompts\text;

/**
 * The Composer vendor of a new module, which also starts its namespace.
 */
trait AsksForVendor
{
    protected static function vendorNamespace(string $vendor): string
    {
        return Str::studly($vendor);
    }
    /**
     * Null, with an error, for a vendor no namespace can start with.
     */
    protected function resolveVendor(bool $ask): ?string
    {
        $given = $this->option('vendor') ?? ($ask
            ? text(label: 'Vendor (starts the package name and the namespace)', default: $this->defaultVendor(), required: true)
            : $this->defaultVendor());
        $vendor = self::normalizeVendor((string) $given);

        if (preg_match('/^[a-z]/', $vendor) !== 1) {
            $this->error("Invalid vendor '{$given}': start with a letter and use letters, digits and hyphens only (e.g. acme).");

            return null;
        }

        return $vendor;
    }

    private static function normalizeVendor(string $vendor): string
    {
        return mb_trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(Str::ascii($vendor))), '-');
    }

    /**
     * The vendor of the project; a project that kept Laravel's name goes by its folder.
     */
    private function defaultVendor(): string
    {
        $composer = json_decode((string) @file_get_contents(base_path('composer.json')), true);
        $name = is_array($composer) ? (string) ($composer['name'] ?? '') : '';
        $vendor = str_contains($name, '/') ? Str::before($name, '/') : '';

        if ($vendor === '' || $vendor === 'laravel') {
            $vendor = basename(base_path());
        }

        return (string) preg_replace('/^[^a-z]+/', '', self::normalizeVendor($vendor)) ?: 'my-company';
    }
}
