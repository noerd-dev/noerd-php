<?php

declare(strict_types=1);

namespace Noerd\Data\Positions;

use Illuminate\Support\Str;

/**
 * An immutable column of a position table.
 */
final class PositionColumn
{
    public const TYPES = ['text', 'number', 'date', 'checkbox', 'select'];

    /**
     * Column widths, narrow to wide; `auto` takes what the table leaves.
     */
    public const WIDTHS = ['auto', 'xs', 'sm', 'md', 'lg', 'xl'];

    public const DEFAULT_WIDTH = 'md';

    /**
     * @param  array<int, array{value: mixed, label: string}>  $options
     */
    private function __construct(
        public readonly string $field,
        public readonly string $label,
        public readonly string $type = 'text',
        public readonly string $width = self::DEFAULT_WIDTH,
        public readonly bool $locked = false,
        public readonly bool $readOnly = false,
        public readonly int|float|string|null $step = null,
        public readonly array $options = [],
        public readonly string $placeholder = '',
    ) {}

    public static function make(string $field): self
    {
        return new self(field: $field, label: Str::headline($field));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $step = $data['step'] ?? null;

        return new self(
            field: (string) ($data['field'] ?? ''),
            label: (string) ($data['label'] ?? Str::headline((string) ($data['field'] ?? ''))),
            type: in_array($data['type'] ?? null, self::TYPES, true) ? $data['type'] : 'text',
            width: in_array($data['width'] ?? null, self::WIDTHS, true) ? $data['width'] : self::DEFAULT_WIDTH,
            locked: (bool) ($data['locked'] ?? false),
            readOnly: (bool) ($data['readOnly'] ?? false),
            step: is_int($step) || is_float($step) || is_string($step) ? $step : null,
            options: self::normalizeOptions(is_array($data['options'] ?? null) ? $data['options'] : []),
            placeholder: is_string($data['placeholder'] ?? null) ? $data['placeholder'] : '',
        );
    }

    public function label(string $label): self
    {
        return $this->with(['label' => $label]);
    }

    public function type(string $type): self
    {
        return $this->with(['type' => in_array($type, self::TYPES, true) ? $type : 'text']);
    }

    public function number(int|float|string|null $step = null): self
    {
        return $this->with(['type' => 'number', 'step' => $step ?? $this->step]);
    }

    public function date(): self
    {
        return $this->type('date');
    }

    public function checkbox(): self
    {
        return $this->type('checkbox');
    }

    public function width(string $width): self
    {
        return $this->with(['width' => $width]);
    }

    public function readOnly(bool $readOnly = true): self
    {
        return $this->with(['readOnly' => $readOnly]);
    }

    public function step(int|float|string|null $step): self
    {
        return $this->with(['step' => $step]);
    }

    /**
     * A `value => label` map or a list of `value` / `label` rows; makes the column a select.
     *
     * @param  array<int|string, mixed>  $options
     */
    public function options(array $options): self
    {
        return $this->with(['options' => self::normalizeOptions($options), 'type' => 'select']);
    }

    public function placeholder(string $placeholder): self
    {
        return $this->with(['placeholder' => $placeholder]);
    }

    /**
     * @return array{field: string, label: string, type: string, width: string, locked: bool, readOnly: bool, step: int|float|string|null, options: array<int, array{value: mixed, label: string}>, placeholder: string}
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'label' => $this->label,
            'type' => $this->type,
            'width' => $this->width,
            'locked' => $this->locked,
            'readOnly' => $this->readOnly,
            'step' => $this->step,
            'options' => $this->options,
            'placeholder' => $this->placeholder,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function with(array $overrides): self
    {
        return self::fromArray(array_merge($this->toArray(), $overrides));
    }

    /**
     * @param  array<int|string, mixed>  $options
     * @return array<int, array{value: mixed, label: string}>
     */
    private static function normalizeOptions(array $options): array
    {
        $normalized = [];

        foreach ($options as $key => $option) {
            if (is_array($option)) {
                if (! array_key_exists('value', $option)) {
                    continue;
                }

                $normalized[] = [
                    'value' => $option['value'],
                    'label' => (string) ($option['label'] ?? $option['value']),
                ];

                continue;
            }

            if (is_scalar($option)) {
                $normalized[] = ['value' => $key, 'label' => (string) $option];
            }
        }

        return $normalized;
    }
}
