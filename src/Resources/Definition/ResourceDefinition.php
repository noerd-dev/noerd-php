<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use Error;
use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Field;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;

/**
 * The contract of one resource: identity, channels, operations and fields.
 *
 * @internal
 */
final readonly class ResourceDefinition
{
    /**
     * @param  class-string<Resource>  $resource
     * @param  class-string<Model>  $model
     * @param  list<string>  $channels
     * @param  list<Operation>  $operations
     * @param  array<string, array<string, mixed>>|null  $fields
     * @param  list<string>  $internal
     * @param  list<string>  $readOnly
     * @param  list<string>  $createOnly
     * @param  list<string>  $writeOnly
     * @param  list<string>  $filterable
     * @param  array<string, array<string, mixed>>|null  $identifier
     * @param  array<string, array<string, mixed>>  $filters
     * @param  list<string>|null  $sort
     * @param  array<string, string>  $hints
     * @param  array<string, array<string, mixed>>  $actions
     */
    public function __construct(
        public string $key,
        public string $plural,
        public string $label,
        public string $resource,
        public string $model,
        public string $file,
        public string $about = '',
        public array $channels = [],
        public array $operations = [],
        public ?string $tenantColumn = 'tenant_id',
        public bool $ownsModel = true,
        public ?array $fields = [],
        public array $internal = [],
        public array $readOnly = [],
        public array $createOnly = [],
        public array $writeOnly = [],
        public array $filterable = [],
        public ?array $identifier = null,
        public array $filters = [],
        public ?array $sort = null,
        public array $hints = [],
        public array $actions = [],
        public bool $fromScreens = false,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $specs
     * @return list<Field>
     */
    public static function buildFields(array $specs): array
    {
        $fields = [];

        foreach ($specs as $name => $spec) {
            $fields[] = Field::fromArray((string) $name, $spec);
        }

        return $fields;
    }

    /**
     * Built fresh on every call because a Field is mutable.
     *
     * @return list<Field>
     */
    public function fields(): array
    {
        return self::buildFields($this->fieldSpecs());
    }

    public function derivesFields(): bool
    {
        return $this->fields === null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function fieldSpecs(): array
    {
        $specs = $this->fields ?? [...TableFields::specs($this), ...ScreenFields::specs($this)];

        foreach ($specs as $name => $spec) {
            if ($this->isWrittenByNoChannel((string) $name)) {
                unset($spec['createOnly']);
                $specs[$name] = [...$spec, 'readOnly' => true];
            }
        }

        return $specs;
    }

    /**
     * Whether no channel writes the field: a type without create and update, or a timestamp.
     */
    public function isWrittenByNoChannel(string $field): bool
    {
        return ! $this->writes() || in_array($field, self::timestampColumns($this->model), true);
    }

    public function writes(): bool
    {
        return in_array(Operation::Create, $this->operations, true) || in_array(Operation::Update, $this->operations, true);
    }

    /**
     * @return list<Field>|null
     */
    public function identifierFields(): ?array
    {
        return $this->identifier === null ? null : self::buildFields($this->identifier);
    }

    /**
     * @return list<Field>
     */
    public function filterFields(): array
    {
        return self::buildFields($this->filters);
    }

    /**
     * @return list<string>
     */
    private static function timestampColumns(string $model): array
    {
        /** @var array<string, list<string>> $columns */
        static $columns = [];

        if (! array_key_exists($model, $columns)) {
            try {
                $instance = new $model();
                $columns[$model] = $instance instanceof Model && $instance->usesTimestamps()
                    ? array_values(array_filter([$instance->getCreatedAtColumn(), $instance->getUpdatedAtColumn()]))
                    : [];
            } catch (Error) {
                $columns[$model] = [];
            }
        }

        return $columns[$model];
    }
}
