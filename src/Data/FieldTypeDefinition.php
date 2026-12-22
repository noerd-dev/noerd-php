<?php

declare(strict_types=1);

namespace Noerd\Data;

use Closure;

/**
 * How a YAML field type renders: the element the frontend draws it with and what the element shows besides the value.
 */
final class FieldTypeDefinition
{
    /**
     * @param  (Closure(array<string, mixed>, array<string, mixed>, int|string|null): array<string, mixed>)|null  $resolver
     * @param  array<string, mixed>|(Closure(array<string, mixed>): array<string, mixed>)|null  $binds
     * @param  (Closure(array<string, mixed>, mixed, array<string, mixed>): list<mixed>)|null  $rules
     */
    public function __construct(
        public string $target,
        public ?Closure $resolver = null,
        public array|Closure|null $binds = null,
        public bool $unbound = false,
        public ?Closure $rules = null,
    ) {}

    /**
     * @param  (Closure(array<string, mixed>, array<string, mixed>, int|string|null): array<string, mixed>)|null  $resolver
     */
    public static function element(string $target, ?Closure $resolver = null): self
    {
        return new self($target, $resolver);
    }

    /**
     * The resource field this type writes when no column holds it; without it the field is read-only.
     *
     * @param  array<string, mixed>|(Closure(array<string, mixed>): array<string, mixed>)  $spec
     */
    public function binds(array|Closure $spec): self
    {
        $this->binds = $spec;

        return $this;
    }

    /**
     * The validation rules of a field of this type on every channel, given the field, the stored value and the stored record.
     *
     * @param  Closure(array<string, mixed>, mixed, array<string, mixed>): list<mixed>  $rules
     */
    public function validates(Closure $rules): self
    {
        $this->rules = $rules;

        return $this;
    }

    /**
     * A type that holds no value of the record: its YAML field needs no `name`.
     */
    public function unbound(): self
    {
        $this->unbound = true;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>|null
     */
    public function boundSpec(array $field): ?array
    {
        return $this->binds instanceof Closure ? ($this->binds)($field) : $this->binds;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return list<mixed>
     */
    public function rulesFor(array $field, mixed $storedValue = null, array $record = []): array
    {
        return $this->rules === null ? [] : ($this->rules)($field, $storedValue, $record);
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function resolveProps(array $field, array $record = [], int|string|null $modelId = null): array
    {
        return $this->resolver === null ? [] : ($this->resolver)($field, $record, $modelId);
    }
}
