<?php

declare(strict_types=1);

namespace Noerd\Resources\Core;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\AdminLanguages;
use Noerd\Helpers\LayoutFields;
use Noerd\Layout\OptionSource;
use Noerd\Models\NoerdLanguage;
use Noerd\Resources\ModelResource;

/**
 * The languages of a tenant, chosen from the installed translations. The default and the last language stay.
 */
class NoerdLanguageResource extends ModelResource
{
    protected string|false|null $listYaml = 'noerd::setup-languages-list';

    protected string|false|null $detailYaml = 'noerd::setup-language-detail';
    public static function model(): string
    {
        return NoerdLanguage::class;
    }

    public static function contract(): array
    {
        return [
            'label' => 'language',
            'fields' => [
                'code' => [
                    'type' => 'string',
                    'required' => true,
                    'sortable' => true,
                    'description' => 'A language tag such as "de" or "en-GB", unique per tenant.',
                    'max' => 10,
                ],
                'name' => ['type' => 'string', 'required' => true, 'sortable' => true, 'max' => 255],
                'is_active' => ['type' => 'boolean', 'omittable' => true, 'sortable' => true],
                'is_default' => ['type' => 'boolean', 'omittable' => true, 'sortable' => true],
                'sort_order' => ['type' => 'integer', 'omittable' => true, 'sortable' => true],
            ],
        ];
    }

    public function defaults(array $given = []): array
    {
        return ['sort_order' => ((int) NoerdLanguage::max('sort_order')) + 1, 'is_active' => true];
    }

    /**
     * The name follows the chosen language until somebody writes one of their own.
     */
    public function reactions(): array
    {
        return [
            'code' => function (array $values, ?Model $record): array {
                $name = mb_trim((string) ($values['name'] ?? ''));
                $languages = AdminLanguages::available();

                if ($name === '' || in_array($name, $languages, true)) {
                    $values['name'] = $languages[$values['code'] ?? ''] ?? $name;
                }

                return $values;
            },
        ];
    }

    /**
     * A new language is one the tenant does not have yet.
     */
    public function detailLayout(array $layout, array $query, ?string $modelId): array
    {
        if ($modelId !== null) {
            return $layout;
        }

        $languages = array_diff_key(AdminLanguages::available(), array_flip(NoerdLanguage::query()->pluck('code')->all()));
        $options = array_map(
            fn(string $code, string $name): array => ['value' => $code, 'label' => $name],
            array_keys($languages),
            $languages,
        );

        $layout['fields'] = LayoutFields::map(
            $layout['fields'] ?? [],
            fn(array $field): array => OptionSource::picklist($field) === AdminLanguages::PICKLIST ? [...$field, 'options' => $options] : $field,
        );

        return $layout;
    }

    public function performCreate(array $data): Model
    {
        $this->assertCode($data, null);

        return parent::performCreate($data);
    }

    public function performUpdate(Model $record, array $data): Model
    {
        $this->assertCode($data, (int) $record->getKey());

        return parent::performUpdate($record, $data);
    }

    /**
     * The code ends up in markup, script and the locale: a language tag only.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertCode(array $data, ?int $ignoreId): void
    {
        if (! array_key_exists('code', $data)) {
            return;
        }

        $code = is_string($data['code']) ? mb_trim($data['code']) : '';

        if (preg_match(NoerdLanguage::CODE_PATTERN, $code) !== 1) {
            throw ValidationException::withMessages(['code' => __('The code must be a language code such as "de" or "en-GB".')]);
        }

        $taken = NoerdLanguage::query()
            ->where('code', $code)
            ->when($ignoreId !== null, fn($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['code' => __('A language with this code already exists.')]);
        }

        $isKept = $ignoreId !== null && NoerdLanguage::query()->whereKey($ignoreId)->value('code') === $code;

        if (! $isKept && ! array_key_exists($code, AdminLanguages::available())) {
            throw ValidationException::withMessages(['code' => __('No translation is installed for this language.')]);
        }
    }
}
