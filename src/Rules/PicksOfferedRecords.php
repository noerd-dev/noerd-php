<?php

declare(strict_types=1);

namespace Noerd\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Noerd\Helpers\PickManyField;

/**
 * The ids of a `pickMany` field, checked against its `filters:` as the record will be saved.
 */
final class PicksOfferedRecords implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param  array<string, mixed>  $field
     * @param  list<string>  $stored
     * @param  array<string, mixed>  $record
     */
    public function __construct(
        private readonly array $field,
        private readonly array $stored,
        private readonly array $record,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        PickManyField::check($this->field, $value, $this->stored, array_replace_recursive($this->record, $this->data), $fail);
    }
}
