<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Data\CountSource;
use Noerd\Data\FieldTypeDefinition;
use Noerd\Layout\ListCellFormatter;
use Noerd\Resources\ResourceContext;
use Noerd\Services\CountResolverService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Uploads\UploadField;

/**
 * The detail field types the package ships, mapped to their frontend elements.
 *
 * @internal
 */
final class BuiltInFieldTypes
{
    /** @var array<string, string> */
    private const ELEMENTS = [
        'select' => 'input-select',
        'picklist' => 'picklist',
        'setupCollectionSelect' => 'setup-collection-select',
        'belongsToMany' => 'belongs-to-many',
        'checkbox' => 'checkbox',
        'richText' => 'rich-text',
        'translatableRichText' => 'translatable-rich-text',
        'translatableText' => 'translatable-text',
        'translatableTextarea' => 'translatable-textarea',
        'currency' => 'input-currency',
        'textarea' => 'input-textarea',
        'spacer' => 'spacer',
        'phone' => 'phone',
        'email' => 'email',
        'notice' => 'notice',
        'tenantAccess' => 'tenant-access',
        'languageSwitch' => 'language-switch',
    ];

    /**
     * The value a lookup answers for the record, formatted like a cell of `valueType`.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array{value: string|null}
     */
    public static function lookup(array $field, array $record, int|string|null $modelId): array
    {
        $source = CountSource::of(['lookup' => $field['lookup'] ?? null, 'arguments' => $field['arguments'] ?? []]);
        $value = $source === null || $modelId === null || $modelId === '' ? null : app(CountResolverService::class)->resolve(
            $source,
            null,
            ResourceContext::screen()->nested(),
            ['modelId' => $modelId, 'record' => $record],
        );

        return ['value' => $value === null ? null : ListCellFormatter::format($value, ['type' => $field['valueType'] ?? 'text'])];
    }

    public static function register(FieldTypeRegistryService $fieldTypeRegistryService): void
    {
        foreach (self::ELEMENTS as $type => $element) {
            $fieldTypeRegistryService->register($type, FieldTypeDefinition::element("noerd::{$element}"));
        }

        $fieldTypeRegistryService->register('file', FieldTypeDefinition::element('noerd::file', UploadField::resolver('file'))->binds(UploadField::spec(...)));
        $fieldTypeRegistryService->register('dropzone', FieldTypeDefinition::element('noerd::dropzone', UploadField::resolver('file'))->binds(UploadField::spec(...)));
        $fieldTypeRegistryService->register('image', FieldTypeDefinition::element('noerd::image', UploadField::resolver('image')));

        $fieldTypeRegistryService->register('mediaFile', FieldTypeDefinition::element('noerd::media-file', MediaFileField::resolve(...))
            ->binds(['type' => 'integer', 'nullable' => true])
            ->validates(MediaFileField::rules(...)));
        $fieldTypeRegistryService->register('pickMany', FieldTypeDefinition::element('noerd::pick-many', PickManyField::resolve(...))
            ->binds(PickManyField::SPEC)
            ->validates(PickManyField::rules(...)));

        $fieldTypeRegistryService->register('lookup', FieldTypeDefinition::element('noerd::lookup', self::lookup(...))->unbound());

        // Only machine clients send a map value: it draws nothing on a screen.
        $fieldTypeRegistryService->register('map', FieldTypeDefinition::element('noerd::spacer')->binds(['type' => 'map', 'nullable' => true]));
    }
}
