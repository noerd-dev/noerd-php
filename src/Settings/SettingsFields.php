<?php

declare(strict_types=1);

namespace Noerd\Settings;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\SecretNames;
use Noerd\Layout\FieldNames;
use Noerd\Layout\OptionSource;
use Noerd\Resources\ResourceLayoutResolver;

/**
 * The fields of a settings form by name.
 */
final readonly class SettingsFields
{
    private const UNBOUND_TYPES = ['spacer', 'block'];

    /**
     * @param  array<string, array<string, mixed>>  $fields
     */
    private function __construct(public array $fields, private Settings $settings) {}

    public static function of(Settings $settings): self
    {
        $layout = $settings->layout();
        $fields = [];

        LayoutFields::walk(is_array($layout['fields'] ?? null) ? $layout['fields'] : [], function (array $field) use (&$fields): void {
            $name = FieldNames::of($field);

            if (is_string($name) && $name !== '' && ! in_array($field['type'] ?? null, self::UNBOUND_TYPES, true)) {
                $fields[$name] = $field;
            }
        });

        return new self($fields, $settings);
    }

    public function has(string $name): bool
    {
        return isset($this->fields[$name]);
    }

    public function isReadOnly(string $name): bool
    {
        return ! empty($this->fields[$name]['readOnly']);
    }

    /**
     * A secret is written, never read.
     */
    public function isSecret(string $name): bool
    {
        return ($this->fields[$name]['type'] ?? null) === 'password' || SecretNames::matches(Str::afterLast($name, '.'));
    }

    /**
     * The values a reader gets: what the form shows or its conditions read, a secret as null.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function shown(array $values): array
    {
        $shown = [];

        foreach ([...array_keys($this->fields), ...ResourceLayoutResolver::conditioned($this->settings->layout())] as $name) {
            if (Arr::has($values, $name)) {
                Arr::set($shown, $name, $this->isSecret($name) ? null : Arr::get($values, $name));
            }
        }

        return $shown;
    }

    /**
     * @return list<string>
     */
    public function writable(): array
    {
        return array_values(array_filter(array_keys($this->fields), fn(string $name): bool => ! $this->isReadOnly($name)));
    }

    /**
     * The writable values a form sent, by field name.
     *
     * @return array<string, mixed>
     */
    public function sent(mixed $record): array
    {
        $sent = [];

        foreach (is_array($record) ? $this->writable() : [] as $name) {
            if (Arr::has($record, $name)) {
                $sent[$name] = Arr::get($record, $name);
            }
        }

        return $sent;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        $described = [];

        foreach ($this->fields as $name => $field) {
            $described[] = array_filter([
                'name' => $name,
                'label' => isset($field['label']) ? __((string) $field['label']) : null,
                'type' => $field['type'] ?? 'text',
                'description' => isset($field['helpText']) ? __((string) $field['helpText']) : null,
                'required' => ! empty($field['required']) ? true : null,
                'read_only' => $this->isReadOnly($name) ? true : null,
                'write_only' => $this->isSecret($name) ? true : null,
                'options' => OptionSource::rows($field),
                'collection' => OptionSource::collection($field)['key'] ?? null,
            ], fn(mixed $value): bool => $value !== null);
        }

        return $described;
    }
}
