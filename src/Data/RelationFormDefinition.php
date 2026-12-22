<?php

declare(strict_types=1);

namespace Noerd\Data;

use Closure;

/**
 * One relation form: the Eloquent relation behind the YAML key, its fields and how it is persisted.
 */
final class RelationFormDefinition
{
    /**
     * @param  array<int, string>  $fields
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     */
    private function __construct(
        public readonly string $relation,
        public readonly array $fields,
        public ?Closure $persistUsing = null,
        public ?Closure $persistWhen = null,
        public array $rules = [],
        public array $messages = [],
    ) {}

    /**
     * @param  array<int, string>  $fields
     */
    public static function make(string $relation, array $fields = []): self
    {
        return new self($relation, $fields);
    }

    /**
     * @param  Closure(\Illuminate\Database\Eloquent\Model, array<string, mixed>): void  $callback
     */
    public function persistUsing(Closure $callback): self
    {
        $this->persistUsing = $callback;

        return $this;
    }

    /**
     * @param  Closure(array<string, mixed>): bool  $callback
     */
    public function persistWhen(Closure $callback): self
    {
        $this->persistWhen = $callback;

        return $this;
    }

    /**
     * Rules by bare field name, applied only when the form would be persisted.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     */
    public function validateUsing(array $rules, array $messages = []): self
    {
        $this->rules = $rules;
        $this->messages = $messages;

        return $this;
    }
}
