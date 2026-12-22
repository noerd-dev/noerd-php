<?php

declare(strict_types=1);

namespace Noerd\Resources\Core;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\SetupFieldTypeConverter;
use Noerd\Layout\FieldRules;
use Noerd\Layout\FieldVisibility;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Resource;
use Noerd\Services\SetupCollectionService;

/**
 * The entries of the setup collections, validated against their collection definition.
 */
class NoerdCollectionEntryResource extends Resource
{
    private const COLUMN_WIDTHS = ['image' => 0.8, 'translatableText' => 1.2, 'translatableTextarea' => 1.5];

    protected string|false|null $listYaml = 'noerd::setup-collections-list';

    protected string|false|null $detailYaml = 'noerd::setup-collection-detail';
    public static function model(): string
    {
        return NoerdCollectionEntry::class;
    }

    public static function contract(): array
    {
        return [
            'label' => 'setup collection entry',
            'fields' => [
                'collection' => [
                    'type' => 'string',
                    'required' => true,
                    'createOnly' => true,
                    'filterable' => true,
                    'description' => 'The key of the collection definition, e.g. units.',
                    'max' => 255,
                ],
                'sort_order' => ['type' => 'integer', 'omittable' => true, 'sortable' => true],
                'data' => ['type' => 'map', 'nullable' => true, 'description' => 'The values of the fields the collection definition declares.'],
                'updated_at' => ['type' => 'datetime', 'sortable' => true],
                'entry_title' => ['type' => 'string', 'readOnly' => true, 'description' => 'What names the entry: the first value of its data.'],
            ],
        ];
    }

    public function eagerLoads(): array
    {
        return [
            'collection',
        ];
    }

    public function currentValue(Model $record, string $field): mixed
    {
        if ($field === 'collection') {
            $key = $record->collection?->collection_key;

            return is_string($key) ? mb_strtolower($key) : null;
        }

        if ($field === 'entry_title') {
            return self::entryTitle((array) $record->data);
        }

        return parent::currentValue($record, $field);
    }

    public function applyFilters(Builder $query, array $filters): void
    {
        $collection = $filters['collection'] ?? null;
        unset($filters['collection']);

        if (is_string($collection) && $collection !== '') {
            $query->whereHas('collection', fn(Builder $parent) => $parent->where('collection_key', mb_strtoupper($collection)));
        }

        parent::applyFilters($query, $filters);
    }

    public function order(Builder $query, ?string $sort = null, string $direction = 'asc'): void
    {
        if ($sort !== null) {
            parent::order($query, $sort, $direction);

            return;
        }

        $query->orderBy($query->qualifyColumn('sort_order'))->orderByDesc($query->qualifyColumn('created_at'));
    }

    public function defaults(array $given = []): array
    {
        return ['sort_order' => 0];
    }

    /**
     * A column per field of the collection the address names, in the language chosen above the list.
     */
    public function listLayout(array $config, array $query): array
    {
        $definition = self::schemaOf($query['collection'] ?? null);
        $chosen = data_get($query, 'filter.language');

        if (is_string($chosen) && in_array($chosen, NoerdLanguage::activeCodes(), true)) {
            session([NoerdLanguage::SESSION_KEY => $chosen]);
        }

        $columns = [];
        LayoutFields::walk($definition['fields'] ?? [], function (array $field) use (&$columns): void {
            if (self::bindsValue($field)) {
                $type = (string) ($field['type'] ?? 'text');
                $columns[] = [
                    'field' => 'data.' . $field['field'],
                    'label' => (string) ($field['label'] ?? ''),
                    'type' => $type === 'image' ? 'boolCheck' : 'text',
                    'translatable' => str_starts_with($type, 'translatable'),
                    'width' => self::COLUMN_WIDTHS[$type] ?? 1.0,
                ];
            }
        });

        return [
            ...$config,
            'title' => $definition['listTitle'] ?? $definition['title'] ?? '',
            'defaultSort' => ['field' => 'sort_order', 'direction' => 'asc'],
            'actions' => [[
                'label' => 'New Entry',
                'route' => 'noerd.collections.create',
                'arguments' => ['collection' => '$collection'],
            ]],
            'filters' => [[
                'field' => 'language',
                'label' => 'Language',
                'options' => ['picklist' => NoerdLanguage::ACTIVE_OPTIONS],
                'default' => NoerdLanguage::selectedCode(),
            ]],
            'columns' => [
                ...$columns,
                ['field' => 'sort_order', 'label' => 'Sort Order', 'type' => 'number', 'width' => 0.6],
                ['field' => 'updated_at', 'label' => 'Last Modified', 'type' => 'datetime', 'width' => 0.6],
            ],
        ];
    }

    /**
     * The form the definition of the collection describes; an entry only under its own collection.
     */
    public function screenLayout(array $layout, array $query, ?string $modelId): array
    {
        $key = $query['collection'] ?? null;
        $definition = self::schemaOf($key);
        $own = $modelId === null ? null : NoerdCollectionEntry::query()->with('collection')->find($modelId)?->collection?->collection_key;
        abort_if($modelId !== null && (! is_string($own) || mb_strtolower($own) !== mb_strtolower((string) $key)), 404);

        $languages = NoerdLanguage::query()->where('is_active', true)->orderBy('is_default', 'desc')->orderBy('sort_order')->get(['code', 'name']);

        return [
            ...$layout,
            'title' => $definition['title'] ?? 'Entry',
            'fields' => [
                ...($languages->count() > 1 ? [[
                    'type' => 'languageSwitch',
                    'span' => 9,
                    'languages' => $languages->map(fn(NoerdLanguage $language): array => ['code' => (string) $language->code, 'name' => (string) $language->name])->all(),
                    'url' => route('noerd.languages.select', absolute: false),
                ]] : [['type' => 'spacer', 'span' => 9]]),
                ['field' => 'sort_order', 'label' => 'Sort Order', 'type' => 'number', 'span' => 3],
                ...LayoutFields::map(
                    is_array($definition['fields'] ?? null) ? $definition['fields'] : [],
                    fn(array $field): array => self::bindsValue($field) ? [...$field, 'field' => 'data.' . $field['field']] : $field,
                ),
            ],
        ];
    }

    public function performCreate(array $data): Model
    {
        $key = mb_strtolower((string) $data['collection']);

        $parent = NoerdCollection::query()->firstOrCreate(
            ['collection_key' => mb_strtoupper($key)],
            ['name' => SetupCollectionService::getCollectionFields($key)['listTitle'] ?? ucfirst($key)],
        );

        $entry = new NoerdCollectionEntry();
        $entry->forceFill([
            'collection_id' => $parent->getKey(),
            'data' => $this->entryData($key, is_array($data['data'] ?? null) ? $data['data'] : []),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ])->save();

        return $entry;
    }

    public function performUpdate(Model $record, array $data): Model
    {
        $key = (string) $this->currentValue($record, 'collection');

        if (array_key_exists('data', $data)) {
            $stored = $record->getAttribute('data');
            $record->data = $this->entryData($key, is_array($data['data']) ? $data['data'] : [], is_array($stored) ? $stored : []);
        }

        if (array_key_exists('sort_order', $data)) {
            $record->sort_order = (int) $data['sort_order'];
        }

        $record->save();

        return $record;
    }

    /**
     * An entry is referenced by its values, never by its id, so nothing blocks deleting it.
     */
    public function performDelete(Model $record): void
    {
        $record->delete();
    }

    /**
     * Every text value in `data`, in every active language.
     */
    protected function searchWord(Builder $query, string $word, array $columns, array $filters): void
    {
        $collection = $filters['collection'] ?? null;
        $escaped = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word) . '%';
        $keys = is_string($collection) ? $this->searchableKeys($collection) : [];
        $languages = array_filter(NoerdLanguage::activeCodes(), fn(string $code): bool => preg_match('/^[a-z]{2,5}$/i', $code) === 1);

        $query->where(function (Builder $where) use ($keys, $languages, $escaped): void {
            foreach ($keys as $key) {
                $where->orWhereRaw("JSON_EXTRACT(data, \"$.{$key}\") LIKE ? ESCAPE '!'", [$escaped]);

                foreach ($languages as $language) {
                    $where->orWhereRaw("JSON_EXTRACT(data, \"$.{$key}.{$language}\") LIKE ? ESCAPE '!'", [$escaped]);
                }
            }

            // No searchable field: an empty group would match every entry.
            if ($keys === []) {
                $where->whereRaw('1 = 0');
            }
        });
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function bindsValue(array $field): bool
    {
        return is_string($field['field'] ?? null) && $field['field'] !== '' && ! in_array($field['type'] ?? null, ['spacer', 'block'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function schemaOf(mixed $key): array
    {
        $definition = is_string($key) && preg_match('/^[A-Za-z0-9_-]+$/', $key) === 1 ? SetupCollectionService::getCollectionFields(mb_strtolower($key)) : null;

        return is_array($definition) ? $definition : abort(404);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function entryTitle(array $data): ?string
    {
        foreach ($data as $value) {
            if (is_array($value)) {
                $value = reset($value);
            }

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function entryData(string $key, array $values, array $stored = []): array
    {
        $fields = SetupCollectionService::getCollectionFields($key)['fields'] ?? [];
        $rules = [];
        $labels = [];
        $state = $values;

        $collect = function (array $fields) use (&$collect, &$rules, &$labels, $state, $stored): void {
            foreach ($fields as $field) {
                if (! is_array($field) || ! FieldVisibility::visibleOn($field, $state)) {
                    continue;
                }

                if (($field['type'] ?? null) === 'block') {
                    $collect(is_array($field['fields'] ?? null) ? $field['fields'] : []);

                    continue;
                }

                $name = $field['field'] ?? null;

                if (! is_string($name) || $name === '' || ($field['type'] ?? null) === 'spacer') {
                    continue;
                }

                $path = 'data.' . $name;
                $rules[$path] = FieldRules::for($field, [], data_get($stored, $name));
                $labels[$path] = __((string) ($field['label'] ?? ''));
            }
        };
        $collect(is_array($fields) ? $fields : []);

        Validator::make(['data' => $values], array_filter($rules), attributes: array_filter($labels))->validate();

        $declared = [];
        LayoutFields::walk(is_array($fields) ? $fields : [], function (array $field) use (&$declared): void {
            $name = $field['field'] ?? null;
            if (is_string($name) && $name !== '' && ($field['type'] ?? null) !== 'spacer') {
                $declared[] = (string) str($name)->before('.');
            }
        });

        return array_intersect_key(SetupFieldTypeConverter::convertCollectionData($values, $key), array_flip($declared));
    }

    /**
     * Plain field names only: they are interpolated into a JSON path.
     *
     * @return list<string>
     */
    private function searchableKeys(string $collection): array
    {
        $keys = [];

        LayoutFields::walk(SetupCollectionService::getCollectionFields($collection)['fields'] ?? [], function (array $field) use (&$keys): void {
            $key = (is_string($field['field'] ?? null) ? $field['field'] : '');

            if (($field['type'] ?? '') !== 'image' && preg_match('/^[A-Za-z0-9_]+$/', $key) === 1) {
                $keys[] = $key;
            }
        });

        return array_values(array_unique($keys));
    }
}
