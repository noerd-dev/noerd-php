<?php

declare(strict_types=1);

namespace Noerd\Resources;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use NoDiscard;
use Noerd\Services\PicklistRegistryService;
use Noerd\Uploads\FieldUploads;

/**
 * One input field of a resource: its validation rules and its JSON schema.
 */
final class Field
{
    private const TYPES = [
        self::STRING, self::INTEGER, self::NUMBER, self::BOOLEAN, self::DATE, self::DATETIME,
        self::ENUM, self::REFERENCE, self::LIST, self::MAP, self::FILE, self::MIXED,
    ];

    private const KEYS = [
        'type', 'values', 'resource', 'fields', 'required', 'nullable', 'omittable', 'readOnly', 'createOnly', 'writeOnly',
        'sortable', 'filterable', 'description', 'options',
        'max', 'min', 'size', 'between', 'format', 'pattern', 'requiredWithout', 'rules',
        'accept', 'maxSize', 'multiple',
    ];

    private const STRING = 'string';

    private const INTEGER = 'integer';

    private const NUMBER = 'number';

    private const BOOLEAN = 'boolean';

    private const DATE = 'date';

    private const DATETIME = 'datetime';

    private const REFERENCE = 'reference';

    private const ENUM = 'enum';

    private const OBJECT = 'object';

    private const MAP = 'map';

    private const LIST = 'list';

    private const FILE = 'file';

    private const MIXED = 'mixed';

    private bool $required = false;

    private bool $nullable = false;

    private bool $omittable = false;

    private bool $createOnly = false;

    private bool $readOnly = false;

    private bool $writeOnly = false;

    private string $description = '';

    private bool $sortable = false;

    private bool $filterable = false;

    private ?string $optionsName = null;

    /** @var array{accept?: list<string>, maxSize?: int, multiple?: bool} */
    private array $fileSpec = [];

    /** @var list<mixed> */
    private array $extraRules = [];

    /**
     * @param  list<string>  $values
     * @param  list<Field>  $children
     */
    private function __construct(
        public readonly string $name,
        private readonly string $type,
        private readonly array $values = [],
        private readonly array $children = [],
        private readonly ?string $referenceType = null,
    ) {}

    public static function string(string $name): self
    {
        return new self($name, self::STRING);
    }

    public static function integer(string $name): self
    {
        return new self($name, self::INTEGER);
    }

    public static function number(string $name): self
    {
        return new self($name, self::NUMBER);
    }

    public static function boolean(string $name): self
    {
        return new self($name, self::BOOLEAN);
    }

    public static function date(string $name): self
    {
        return new self($name, self::DATE);
    }

    public static function datetime(string $name): self
    {
        return new self($name, self::DATETIME);
    }

    /**
     * The id of a record of another resource, checked against the tenant.
     */
    public static function reference(string $name, string $type): self
    {
        return new self($name, self::REFERENCE, referenceType: $type);
    }

    /**
     * @param  list<string>  $values
     */
    public static function enum(string $name, array $values): self
    {
        return new self($name, self::ENUM, values: array_values($values));
    }

    /**
     * @param  list<Field>  $properties
     */
    public static function object(string $name, array $properties): self
    {
        return new self($name, self::OBJECT, children: $properties);
    }

    public static function map(string $name): self
    {
        return new self($name, self::MAP);
    }

    /**
     * @param  list<Field>  $itemProperties
     */
    public static function list(string $name, array $itemProperties): self
    {
        return new self($name, self::LIST, children: $itemProperties);
    }

    /**
     * An uploaded file, handed on as a {@see \Noerd\Uploads\TemporaryUpload}.
     *
     * @param  list<string>  $accept  extensions
     * @param  int  $maxSize  kilobytes
     */
    public static function file(string $name, array $accept = [], int $maxSize = 0, bool $multiple = false): self
    {
        $field = new self($name, self::FILE);
        $field->fileSpec = array_filter(['accept' => $accept, 'maxSize' => $maxSize, 'multiple' => $multiple]);

        return $field;
    }

    public static function mixed(string $name): self
    {
        return new self($name, self::MIXED);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public static function fromArray(string $name, array $spec, string $path = ''): self
    {
        $path = $path === '' ? $name : $path;
        $type = $spec['type'] ?? null;

        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException(sprintf('Field [%s]: type must be one of %s.', $path, implode(', ', self::TYPES)));
        }

        foreach (array_keys($spec) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                throw new InvalidArgumentException(sprintf('Field [%s]: unknown key [%s].', $path, $key));
            }
        }

        $field = match ($type) {
            self::ENUM => self::enum($name, self::listOfStrings($spec['values'] ?? null, $path, 'values')),
            self::REFERENCE => self::reference($name, is_string($spec['resource'] ?? null) && $spec['resource'] !== ''
                ? $spec['resource']
                : throw new InvalidArgumentException(sprintf('Field [%s]: a reference names its resource.', $path))),
            self::LIST => self::list($name, self::childrenFromArray($spec['fields'] ?? null, $path)),
            default => new self($name, $type),
        };

        foreach ($spec as $key => $value) {
            match ($key) {
                'required' => $value === true ? $field->required() : null,
                'nullable' => $value === true ? $field->nullable() : null,
                'omittable' => $value === true ? $field->omittable() : null,
                'readOnly' => $value === true ? $field->readOnly() : null,
                'createOnly' => $value === true ? $field->createOnly() : null,
                'writeOnly' => $value === true ? $field->writeOnly() : null,
                'sortable' => $value === true ? $field->sortable() : null,
                'filterable' => $value === true ? $field->filterable() : null,
                'description' => $field->description((string) $value),
                'options' => is_string($value) && $value !== ''
                    ? $field->optionsNamed($value)
                    : throw new InvalidArgumentException(sprintf('Field [%s]: options names a picklist.', $path)),
                'max', 'min', 'size' => is_int($value) || is_float($value)
                    ? $field->rules([$key . ':' . $value])
                    : throw new InvalidArgumentException(sprintf('Field [%s]: %s is a number.', $path, $key)),
                'between' => is_array($value) && count($value) === 2
                    ? $field->rules(['between:' . implode(',', $value)])
                    : throw new InvalidArgumentException(sprintf('Field [%s]: between is a list of two numbers.', $path)),
                'format' => $field->rules([match ($value) {
                    'email' => 'email',
                    'url' => 'url',
                    'uuid' => 'uuid',
                    default => throw new InvalidArgumentException(sprintf('Field [%s]: format is email, url or uuid.', $path)),
                }]),
                'pattern' => is_string($value) && $value !== ''
                    ? $field->rules(['regex:' . $value])
                    : throw new InvalidArgumentException(sprintf('Field [%s]: pattern is a regular expression.', $path)),
                'requiredWithout' => $field->rules(['required_without:' . implode(',', self::listOfStrings((array) $value, $path, 'requiredWithout'))]),
                'rules' => $field->rules(self::listOfStrings($value, $path, 'rules')),
                'accept', 'maxSize', 'multiple' => $field->fileSpec[$key] = $value,
                default => null,
            };
        }

        return $field;
    }

    public function required(): self
    {
        $this->required = true;

        return $this;
    }

    public function nullable(): self
    {
        $this->nullable = true;

        return $this;
    }

    /**
     * May be left out, so the table fills its default, but never emptied.
     */
    public function omittable(): self
    {
        $this->omittable = true;

        return $this;
    }

    /**
     * Neither required nor refused when empty: the form decides whether it must be filled.
     */
    public function optional(): self
    {
        $this->required = false;
        $this->nullable = true;
        $this->omittable = false;

        return $this;
    }

    public function createOnly(): self
    {
        $this->createOnly = true;

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * @param  list<mixed>  $rules
     */
    public function rules(array $rules): self
    {
        $this->extraRules = [...$this->extraRules, ...$rules];

        return $this;
    }

    public function readOnly(): self
    {
        $this->readOnly = true;

        return $this;
    }

    /**
     * Reads as null; an empty value sent for it keeps the stored one.
     */
    public function writeOnly(): self
    {
        $this->writeOnly = true;

        return $this;
    }

    public function sortable(): self
    {
        $this->sortable = true;

        return $this;
    }

    public function filterable(): self
    {
        $this->filterable = true;

        return $this;
    }

    public function optionsNamed(string $name): self
    {
        $this->optionsName = $name;

        return $this;
    }

    public function hasOptions(): bool
    {
        return $this->optionsName !== null;
    }

    public function isSortable(): bool
    {
        return $this->sortable;
    }

    public function isFilterable(): bool
    {
        return $this->filterable;
    }

    /**
     * @return list<array{value: int|string, label: string}>|null
     */
    public function optionsFor(?string $search = null): ?array
    {
        if ($this->optionsName === null) {
            return null;
        }

        $provider = app(PicklistRegistryService::class)->get($this->optionsName)
            ?? throw new InvalidArgumentException("No picklist [{$this->optionsName}] is registered.");

        return PicklistRegistryService::normalize($provider($search));
    }

    #[NoDiscard]
    public function renamed(string $name): self
    {
        return clone($this, ['name' => $name]);
    }

    public function isOmittable(): bool
    {
        return $this->omittable && ! $this->required;
    }

    public function isCreateOnly(): bool
    {
        return $this->createOnly;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function isWriteOnly(): bool
    {
        return $this->writeOnly;
    }

    public function type(): string
    {
        return $this->type;
    }

    /**
     * @return list<string>
     */
    public function enumValues(): array
    {
        return $this->values;
    }

    /**
     * @return list<Field>
     */
    public function children(): array
    {
        return $this->children;
    }

    /**
     * The resources this field and everything inside it refer to, by the key of their rule.
     *
     * @return array<string, string>
     */
    public function references(string $prefix = ''): array
    {
        $key = $prefix . $this->name;
        $references = $this->referenceType === null ? [] : [$key => $this->referenceType];

        foreach ($this->children as $child) {
            $references += $child->references($key . ($this->type === self::LIST ? '.*.' : '.'));
        }

        return $references;
    }

    public function referenceType(): ?string
    {
        return $this->referenceType;
    }

    public function isFile(): bool
    {
        return $this->type === self::FILE;
    }

    /**
     * @return array{accept?: list<string>, maxSize?: int, multiple?: bool}
     */
    public function fileSpec(): array
    {
        return $this->fileSpec;
    }

    public function readValue(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $this->type === self::DATE ? $value->format('Y-m-d') : $value->format(DATE_ATOM),
            $value instanceof BackedEnum => $value->value,
            default => $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return array_filter([
            'name' => $this->name,
            'type' => $this->type,
            'required' => $this->required,
            'nullable' => $this->nullable,
            'omittable' => $this->isOmittable(),
            'read_only' => $this->readOnly,
            'create_only' => $this->createOnly,
            'write_only' => $this->writeOnly,
            'sortable' => $this->sortable,
            'filterable' => $this->filterable,
            'has_options' => $this->hasOptions(),
            'values' => $this->values !== [] ? $this->values : null,
            'reference' => $this->referenceType,
            'description' => $this->description !== '' ? $this->description : null,
            ...$this->fileSpec,
            'fields' => $this->children !== [] ? array_map(fn(Field $child): array => $child->describe(), $this->children) : null,
        ], fn(mixed $value): bool => $value !== null && $value !== false);
    }

    public function schema(JsonSchema $schema, bool $creating): Type
    {
        $type = match ($this->type) {
            self::STRING => $schema->string(),
            self::INTEGER => $schema->integer(),
            self::NUMBER => $schema->number(),
            self::BOOLEAN => $schema->boolean(),
            self::DATE => $schema->string()->format('date'),
            self::DATETIME => $schema->string()->format('date-time'),
            self::REFERENCE => $this->refersByInteger() ? $schema->integer() : $schema->string(),
            self::ENUM => $schema->string()->enum($this->values),
            self::OBJECT => $schema->object($this->childSchemas($schema, $creating)),
            self::MAP => $schema->object(),
            self::LIST => $schema->array()->items($schema->object($this->childSchemas($schema, true))),
            self::FILE => ($this->fileSpec['multiple'] ?? false) ? $schema->array()->items($this->fileSchema($schema)) : $this->fileSchema($schema),
            self::MIXED => $schema->string(),
        };

        $description = $this->description
            . ($this->type === self::DATE ? ' Format YYYY-MM-DD.' : '')
            . ($this->type === self::FILE && ($this->fileSpec['accept'] ?? []) !== [] ? ' Extensions: ' . implode(', ', $this->fileSpec['accept']) . '.' : '')
            . ($this->type === self::REFERENCE ? " The id of a {$this->referenceType} record." : '');
        if (mb_trim($description) !== '') {
            $type->description(mb_trim($description));
        }

        if ($this->nullable) {
            $type->nullable();
        }

        if ($creating && $this->required) {
            $type->required();
        }

        return $type;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function validationRules(bool $creating, string $prefix = ''): array
    {
        $key = $prefix . $this->name;

        $rules = [$key => [...$this->presence($creating), ...$this->typeRules(), ...$this->extraRules]];

        if ($this->type === self::OBJECT) {
            foreach ($this->children as $child) {
                $rules += $child->validationRules($creating, $key . '.');
            }
        }

        if ($this->type === self::LIST) {
            foreach ($this->children as $child) {
                $rules += $child->validationRules(true, $key . '.*.');
            }
        }

        return $rules;
    }

    /**
     * @return list<string>
     */
    private static function listOfStrings(mixed $value, string $path, string $key): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            throw new InvalidArgumentException(sprintf('Field [%s]: %s is a list.', $path, $key));
        }

        return array_map(fn(mixed $item): string => is_scalar($item)
            ? (string) $item
            : throw new InvalidArgumentException(sprintf('Field [%s]: %s holds plain values only.', $path, $key)), $value);
    }

    /**
     * @return list<Field>
     */
    private static function childrenFromArray(mixed $fields, string $path): array
    {
        if (! is_array($fields) || $fields === [] || array_is_list($fields)) {
            throw new InvalidArgumentException(sprintf('Field [%s]: fields is a map of the child fields by name.', $path));
        }

        $children = [];
        foreach ($fields as $name => $spec) {
            if (! is_array($spec)) {
                throw new InvalidArgumentException(sprintf('Field [%s.%s]: a field is a map.', $path, $name));
            }

            $children[] = self::fromArray((string) $name, $spec, $path . '.' . $name);
        }

        return $children;
    }

    /**
     * An omittable value sent empty on a create is dropped before validation, so only an update refuses it.
     *
     * @return list<mixed>
     */
    private function presence(bool $creating): array
    {
        return [
            ...($creating ? [] : ['sometimes']),
            match (true) {
                $this->required => 'required',
                $this->isOmittable() && ! $creating => 'filled',
                default => 'nullable',
            },
        ];
    }

    /**
     * @return list<mixed>
     */
    private function typeRules(): array
    {
        return match ($this->type) {
            self::STRING => ['string'],
            self::INTEGER => ['integer'],
            self::NUMBER => ['numeric'],
            self::BOOLEAN => ['boolean'],
            self::DATE => ['date_format:Y-m-d'],
            self::DATETIME => ['date'],
            self::REFERENCE => [$this->refersByInteger() ? 'integer' : 'string'],
            self::ENUM => [Rule::in($this->values)],
            self::OBJECT, self::MAP => ['array'],
            self::LIST => ['list'],
            self::FILE => [FieldUploads::rule($this->fileSpec)],
            self::MIXED => [],
        };
    }

    private function fileSchema(JsonSchema $schema): Type
    {
        return $schema->object([
            'name' => $schema->string()->description('The file name with its extension.')->required(),
            'content_base64' => $schema->string()->description('The content, base64 encoded.')->required(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    private function childSchemas(JsonSchema $schema, bool $creating): array
    {
        $properties = [];
        foreach ($this->children as $child) {
            $properties[$child->name] = $child->schema($schema, $creating);
        }

        return $properties;
    }

    private function refersByInteger(): bool
    {
        $registry = app(ResourceRegistry::class);

        return $this->referenceType === null || ! $registry->has($this->referenceType) || $registry->get($this->referenceType)->hasIntegerKey();
    }
}
