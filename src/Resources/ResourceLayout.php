<?php

declare(strict_types=1);

namespace Noerd\Resources;

/**
 * What the detail YAML makes of a record type; its fields are the only ones any channel reads and writes.
 */
final readonly class ResourceLayout
{
    /**
     * @param  list<string>  $required
     * @param  list<string>  $readonly
     * @param  array<string, mixed>  $defaults
     * @param  array<string, array<string, mixed>>  $customAttributeFields
     * @param  array<string, string>  $labels
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<string>  $shown
     * @param  list<string>  $scopes
     * @param  list<string>  $actions
     * @param  list<string>  $lookups
     * @param  list<string>  $conditions  what only a condition of the form reads; it is read on every channel, never written
     */
    public function __construct(
        public array $required = [],
        public array $readonly = [],
        public array $defaults = [],
        public array $customAttributeFields = [],
        public array $labels = [],
        public array $fields = [],
        public array $shown = [],
        public array $scopes = [],
        public array $actions = [],
        public bool $exists = false,
        public array $lookups = [],
        public bool $readOnly = false,
        public array $conditions = [],
    ) {}

    public function offers(string $field, bool $creating = false): bool
    {
        if (in_array($field, $this->shown, true) || ($creating && in_array($field, $this->scopes, true))) {
            return true;
        }

        foreach ($this->shown as $name) {
            if (str_starts_with($name, $field . '.')) {
                return true;
            }
        }

        return false;
    }

    public function isReadonly(string $field): bool
    {
        return in_array($field, $this->readonly, true);
    }
}
