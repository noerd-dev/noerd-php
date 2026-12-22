<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Str;
use Locale;
use Noerd\Models\NoerdLanguage;

/**
 * The languages the admin panel can run in: English, the translations of the core and those of the project.
 *
 * @internal
 */
final class AdminLanguages
{
    public const string PICKLIST = 'adminLanguages';

    /**
     * @return array<string, string>
     */
    public static function available(): array
    {
        $codes = ['en'];

        foreach ([dirname(__DIR__, 2) . '/resources/lang', lang_path()] as $directory) {
            foreach (glob($directory . '/*.json') ?: [] as $file) {
                $code = pathinfo($file, PATHINFO_FILENAME);

                if (preg_match(NoerdLanguage::CODE_PATTERN, $code) === 1) {
                    $codes[] = $code;
                }
            }
        }

        $languages = [];

        foreach (array_unique($codes) as $code) {
            $languages[$code] = self::nativeName($code);
        }

        asort($languages);

        return $languages;
    }

    public static function nativeName(string $code): string
    {
        return Str::ucfirst((string) Locale::getDisplayName($code, $code));
    }

    /**
     * The available languages plus the codes the tenant holds already.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return self::available() + NoerdLanguage::query()->pluck('name', 'code')->all();
    }
}
