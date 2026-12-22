<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Container\Container;
use Noerd\Models\NoerdLanguage;

/**
 * A stored value as text: a translatable (JSON) value in the selected language, else its first translation.
 */
final class DisplayValue
{
    public static function normalize(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return self::normalize($decoded);
            }

            return $value;
        }

        if (is_array($value)) {
            $selectedLanguage = self::selectedLanguage();

            if (isset($value[$selectedLanguage]) && is_scalar($value[$selectedLanguage])) {
                return (string) $value[$selectedLanguage];
            }

            foreach ($value as $item) {
                if (is_scalar($item) && $item !== '') {
                    return (string) $item;
                }
            }

            return '';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Also runs in unit tests without a booted application.
     */
    private static function selectedLanguage(): string
    {
        $app = Container::getInstance();

        if ($app->bound('session.store')) {
            return (string) (session(NoerdLanguage::SESSION_KEY) ?? app()->getLocale());
        }

        return $app->bound('config') ? app()->getLocale() : 'en';
    }
}
