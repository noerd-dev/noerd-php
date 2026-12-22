<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Noerd\Data\FieldTypeDefinition;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Helpers\LayoutFields;
use Noerd\Layout\FieldNames;
use Noerd\Presenters\LinkResolver;

final class RelationFieldRegistryService
{
    /** @var array<string, RelationFieldDefinition> */
    private array $definitions = [];

    /** @var array<string, array{types: array<int, string>, storesModelClass: bool}> */
    private array $polymorphic = [];

    public function __construct(
        private readonly FieldTypeRegistryService $fieldTypeRegistryService,
    ) {}

    public function register(string $type, RelationFieldDefinition $definition): void
    {
        $this->definitions[$type] = $definition;

        $this->fieldTypeRegistryService->register($type, FieldTypeDefinition::element(
            $definition->element,
            fn(array $field, array $record, int|string|null $modelId): array => ['relation' => $this->relation($definition, $field, $record)],
        ));
    }

    /**
     * A field whose record may be of several types, named by `typeField`.
     *
     * @param  array<int, string>  $allowedRelationTypes
     */
    public function registerPolymorphic(string $type, array $allowedRelationTypes, bool $storesModelClass = false): void
    {
        $this->polymorphic[$type] = ['types' => $allowedRelationTypes, 'storesModelClass' => $storesModelClass];

        $this->fieldTypeRegistryService->register($type, FieldTypeDefinition::element(
            'noerd::polymorphic-relation-field',
            function (array $field, array $record, int|string|null $modelId) use ($allowedRelationTypes, $storesModelClass): array {
                $typeField = (string) ($field['typeField'] ?? '');
                $current = (string) data_get($record, $typeField, '');
                $types = [];
                $selected = null;

                foreach ($allowedRelationTypes as $allowed) {
                    if (! $this->has($allowed)) {
                        continue;
                    }

                    $definition = $this->definitions[$allowed];
                    $value = $storesModelClass ? $this->morphClassOf($definition) : $allowed;

                    if ($value === null) {
                        continue;
                    }

                    $isCurrent = $current !== '' && $current === $value;
                    $selected = $isCurrent ? $allowed : $selected;
                    $types[$allowed] = [
                        ...$this->relation($definition, $field, $isCurrent ? $record : []),
                        'value' => $value,
                        'label' => __(Str::headline(Str::beforeLast($allowed, 'Relation'))),
                    ];
                }

                return ['typeField' => $typeField, 'types' => $types, 'selected' => $selected];
            },
        ));
    }

    public function isPolymorphic(string $type): bool
    {
        return isset($this->polymorphic[$type]);
    }

    /**
     * The relation a value of the type column names, null for one the field does not offer.
     */
    public function polymorphicTarget(string $type, string $chosen): ?RelationFieldDefinition
    {
        foreach ($chosen === '' ? [] : $this->polymorphic[$type]['types'] ?? [] as $allowed) {
            $definition = $this->definitions[$allowed] ?? null;

            if ($definition !== null && $chosen === ($this->polymorphic[$type]['storesModelClass'] ? $this->morphClassOf($definition) : $allowed)) {
                return $definition;
            }
        }

        return null;
    }

    public function has(string $type): bool
    {
        return isset($this->definitions[$type]);
    }

    public function get(string $type): ?RelationFieldDefinition
    {
        return $this->definitions[$type] ?? null;
    }

    /**
     * The registered relation type behind a `*_id` column: `customer_id` → `customerRelation`.
     */
    public function typeForColumn(string $column): ?string
    {
        if (! str_ends_with($column, '_id')) {
            return null;
        }

        $type = Str::camel(Str::beforeLast($column, '_id')) . 'Relation';

        return $this->has($type) ? $type : null;
    }

    /**
     * @return array<string, RelationFieldDefinition>
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * The fields the relation fields of a model show of a picked record.
     *
     * @return list<string>
     */
    public function pickedFields(string $modelClass): array
    {
        $fields = [];

        foreach ($this->definitions as $definition) {
            if ($definition->modelClass !== null && (is_a($modelClass, $definition->modelClass, true) || is_a($definition->modelClass, $modelClass, true))) {
                $title = app(RelationTitlesService::class)->pickedTitleField($definition);
                $fields = [...$fields, ...$definition->recordFields, ...($title === null ? [] : [$title])];
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * How the related records behind filled-in values are called, so a form shows them.
     *
     * @param  array<int, mixed>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, array{id: int|string, title: string, record: array<string, mixed>|null}>
     */
    public function named(array $fields, array $values): array
    {
        $relations = [];

        LayoutFields::walk($fields, function (array $field) use ($values, &$relations): void {
            $name = FieldNames::of($field);
            $definition = $this->get((string) ($field['type'] ?? ''));
            $id = $name === null ? null : ($values[$name] ?? data_get($values, $name));

            if ($definition !== null && (is_int($id) || (is_string($id) && $id !== ''))) {
                $relations[$name] = ['id' => $id, ...app(RelationTitlesService::class)->forValue($definition, $id)];
            }
        });

        return $relations;
    }

    /**
     * The morph class a `*_type` column holds for a relation type.
     */
    private function morphClassOf(RelationFieldDefinition $definition): ?string
    {
        $modelClass = $definition->modelClass;

        if ($modelClass === null || ! is_subclass_of($modelClass, Model::class)) {
            return null;
        }

        return (new $modelClass())->getMorphClass();
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function relation(RelationFieldDefinition $definition, array $field, array $record): array
    {
        $scope = [];

        foreach ($definition->scope as $parameter => $source) {
            $scope[$parameter] = data_get($record, $source);
        }

        $complete = ! in_array(null, $scope, true);
        $filters = [];

        foreach ($definition->filters as $parameter => $value) {
            $value = is_string($value) && str_starts_with($value, '$') ? data_get($record, mb_substr($value, 1)) : $value;

            if ($value !== null && $value !== '') {
                $filters[$parameter] = $value;
            }
        }

        $relationTitlesService = app(RelationTitlesService::class);
        $id = data_get($record, (string) ($field['field'] ?? ''));
        $related = $relationTitlesService->forValue($definition, $id);
        $detail = $definition->detailRoute === null ? null : LinkResolver::url($definition->detailRoute, ['modelId' => 0, ...$scope]);

        return [
            // The title belongs to this record only: the form may hold another id meanwhile.
            'id' => is_int($id) || is_string($id) ? $id : null,
            'title' => $related['title'],
            'record' => $related['record'],
            'recordFields' => $definition->recordFields,
            'titleField' => $relationTitlesService->pickedTitleField($definition),
            'pickerUrl' => $complete ? LinkResolver::url($definition->listRoute, [...$filters, ...$scope, 'select' => 1]) : null,
            'detailUrl' => $detail === null ? null : preg_replace('#/0(?=/|$|\?)#', '/:id', $detail, 1),
            'createUrl' => $complete && $definition->detailRoute !== null ? LinkResolver::url($definition->detailRoute, $scope) : null,
        ];
    }
}
