<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Contracts\SetupCollectionDefinitionRepositoryContract;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdLanguage;

final class SetupCollectionService
{
    /**
     * Field types a collection definition may use; curated, the field type registry holds types that make no sense here.
     *
     * @var array<string, string>
     */
    public const FIELD_TYPES = [
        'text' => 'Text',
        'textarea' => 'Textarea',
        'translatableText' => 'Translatable Text',
        'translatableTextarea' => 'Translatable Textarea',
        'translatableRichText' => 'Translatable RichText',
        'image' => 'Image',
        'email' => 'E-Mail',
        'phone' => 'Phone',
        'checkbox' => 'Checkbox',
        'select' => 'Select',
        'date' => 'Date',
        'datetime' => 'DateTime',
        'number' => 'Number',
    ];

    private const SELECT_OPTIONS_MEMO = 'noerd.setup-collection-select-options';

    public function __construct(
        private readonly SetupCollectionDefinitionRepositoryContract $repository,
    ) {}

    /**
     * Resolved through the container so tests can mock it.
     *
     * @return array<string, mixed>|null
     */
    public static function getCollectionFields(?string $collection): ?array
    {
        return app(self::class)->resolveCollectionFields($collection);
    }

    /**
     * Select options from a setup collection's entries, labels in the active language.
     *
     * @return array<int, array{value: mixed, label: string}>
     */
    public static function selectOptions(string $collectionKey, string $displayField = 'name', ?string $valueField = null): array
    {
        return app(self::class)->resolveSelectOptions($collectionKey, $displayField, $valueField);
    }

    public static function clearSelectOptionsCache(): void
    {
        RequestStateService::forget(self::SELECT_OPTIONS_MEMO);
    }

    /**
     * Read once per request and key, since a list renders the same picklist for every row.
     *
     * @return array<int, array{value: mixed, label: string}>
     */
    private function resolveSelectOptions(string $collectionKey, string $displayField = 'name', ?string $valueField = null): array
    {
        $locale = NoerdLanguage::selectedCode();
        $memoKey = implode('|', [
            (string) (TenantHelper::currentTenantId()),
            $locale,
            $collectionKey,
            $displayField,
            (string) $valueField,
        ]);

        // Scoped to the request or job, so a queue worker never hands one tenant another's options.
        $memo = &RequestStateService::bucket(self::SELECT_OPTIONS_MEMO);

        if (array_key_exists($memoKey, $memo)) {
            return $memo[$memoKey];
        }

        $collection = NoerdCollection::where('collection_key', $collectionKey)->first();
        if (! $collection) {
            return $memo[$memoKey] = [];
        }

        $defaultCode = NoerdLanguage::defaultCode();
        $options = [];

        foreach ($collection->entries as $entry) {
            $label = $entry->data[$displayField] ?? '';
            if (is_array($label)) {
                $label = $label[$locale] ?? $label[$defaultCode] ?? reset($label) ?: '';
            }

            $options[] = [
                'value' => $valueField ? ($entry->data[$valueField] ?? '') : $entry->id,
                'label' => (string) $label,
            ];
        }

        return $memo[$memoKey] = $options;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveCollectionFields(?string $collection): ?array
    {
        if ($collection === null) {
            return null;
        }

        $definition = $this->repository->resolveFields($collection);

        return $definition;
    }

}
