<?php

declare(strict_types=1);

namespace Noerd\Data;

/**
 * One setup collection definition, read from YAML or a database.
 */
final class SetupCollectionDefinitionData
{
    /**
     * @param  array<int, array{field: string, label: string, type: string, span: int}&array<string, mixed>>  $fields
     */
    public function __construct(
        public string $filename,
        public string $key,
        public string $title,
        public string $listTitle,
        public ?string $description,
        public array $fields,
    ) {}

    /**
     * Build from a YAML-shaped array; additional field keys are preserved.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ?string $filename = null): self
    {
        $resolvedFilename = $filename ?? (string) ($data['filename'] ?? '');
        $key = (string) ($data['key'] ?? mb_strtoupper($resolvedFilename));

        $fields = [];
        foreach ($data['fields'] ?? [] as $field) {
            $name = (string) ($field['field'] ?? '');
            $fields[] = array_merge($field, [
                'field' => $name,
                'label' => (string) ($field['label'] ?? ''),
                'type' => (string) ($field['type'] ?? 'text'),
                'span' => (int) ($field['span'] ?? 6),
            ]);
        }

        return new self(
            filename: $resolvedFilename,
            key: $key,
            title: (string) ($data['title'] ?? ''),
            listTitle: (string) ($data['listTitle'] ?? $resolvedFilename),
            description: $data['description'] ?? null,
            fields: $fields,
        );
    }

    /**
     * @return array{filename: string, key: string, title: string, listTitle: string, description: string|null, fields: array<int, array{field: string, label: string, type: string, span: int}&array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'filename' => $this->filename,
            'key' => $this->key,
            'title' => $this->title,
            'listTitle' => $this->listTitle,
            'description' => $this->description,
            'fields' => $this->fields,
        ];
    }
}
