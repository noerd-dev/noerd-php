<?php

declare(strict_types=1);

namespace Noerd\Settings;

use Illuminate\Validation\Rule;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\Locales;
use Noerd\Models\NoerdSettings;

/**
 * The settings behind Setup → System Settings.
 */
final class SystemSettingsDefinition extends Settings
{
    public function model(): string
    {
        return NoerdSettings::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'locale' => ['required', Rule::in(Locales::SUPPORTED)],
            'default_language' => ['required', Rule::in(array_keys(NoerdSettings::userLanguageOptions()))],
            'currency' => ['required', Rule::in(array_keys(CurrencyHelper::currencies()))],
        ];
    }

    public function load(): array
    {
        $values = parent::load();

        $values['currency'] ??= CurrencyHelper::codeForTenant();
        $values['locale'] = Locales::isSupported($values['locale'] ?? null) ? $values['locale'] : FormatHelper::tenantLocale();
        $values['default_language'] = NoerdSettings::defaultUserLanguage();

        return $values;
    }

    public function save(array $values): void
    {
        parent::save($values);

        CurrencyHelper::clearCache();
    }
}
