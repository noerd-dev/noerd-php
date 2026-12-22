<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\SetupCollectionService;

/**
 * The validation rules of one layout field; readonly fields get no type rules so a stored value never blocks a save.
 */
final class FieldRules
{
    public const FORMATS = ['email', 'url', 'uuid', 'integer', 'time'];

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $columns
     * @param  array<string, mixed>  $record  the stored values of the record, for a rule that reads another field
     * @return array<int, mixed>
     */
    public static function for(array $field, array $columns = [], mixed $storedValue = null, array $record = []): array
    {
        $required = (bool) ($field['required'] ?? false);
        $rules = [$required ? 'required' : 'nullable'];

        if (! empty($field['readOnly'])) {
            return $required ? ['required'] : [];
        }

        return [...$rules, ...self::typeRules($field, $columns, $storedValue, $record), ...self::limits($field)];
    }

    /**
     * The neutral `min:`, `max:`, `pattern:` and `format:` of the YAML.
     *
     * @param  array<string, mixed>  $field
     * @return list<string>
     */
    private static function limits(array $field): array
    {
        $rules = match ($field['format'] ?? null) {
            'email' => ['email'],
            'url' => ['url'],
            'uuid' => ['uuid'],
            'integer' => ['integer'],
            'time' => ['date_format:H:i,H:i:s'],
            default => [],
        };

        foreach (['min', 'max'] as $limit) {
            if (is_numeric($field[$limit] ?? null)) {
                $rules[] = "{$limit}:{$field[$limit]}";
            }
        }

        if (is_string($field['pattern'] ?? null) && $field['pattern'] !== '') {
            // A slash the pattern escaped itself stays as it is.
            $rules[] = 'regex:/' . preg_replace_callback('#\\\\.|/#s', fn(array $match): string => $match[0] === '/' ? '\\/' : $match[0], $field['pattern']) . '/u';
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $columns
     * @param  array<string, mixed>  $record
     * @return array<int, mixed>
     */
    private static function typeRules(array $field, array $columns, mixed $storedValue, array $record): array
    {
        $type = (string) ($field['type'] ?? 'text');

        return match ($type) {
            'email' => ['email'],
            'number', 'currency' => ['numeric'],
            'date', 'datetime' => ['date'],
            'checkbox' => ['boolean'],
            'select' => self::choiceRules($field, $storedValue),
            'text', 'textarea' => self::stringRules($field, $columns),
            default => [
                ...(in_array($type, ['picklist', 'setupCollectionSelect', 'belongsToMany'], true) ? self::choiceRules($field, $storedValue, $type === 'belongsToMany') : []),
                ...app(FieldTypeRegistryService::class)->get($type)?->rulesFor($field, $storedValue, $record) ?? [],
            ],
        };
    }

    /**
     * One of the offered options or the stored value; a field with `allowOther:` takes any value.
     *
     * @param  array<string, mixed>  $field
     * @return array<int, mixed>
     */
    private static function choiceRules(array $field, mixed $storedValue, bool $several = false): array
    {
        if (($field['allowOther'] ?? false) === true) {
            return [];
        }

        $rows = OptionSource::rows($field);

        if ($rows !== null) {
            $values = array_map(fn(mixed $option): mixed => is_array($option) ? ($option['value'] ?? '') : $option, array_values($rows));

            return [OfferedChoice::rule(fn(): array => $values, $storedValue, $several)];
        }

        $picklist = OptionSource::picklist($field);
        $provider = $picklist === null ? null : app(PicklistRegistryService::class)->get($picklist);

        if ($provider !== null) {
            return [OfferedChoice::rule(fn(): array => array_column(PicklistRegistryService::normalize($provider()), 'value'), $storedValue, $several)];
        }

        $collection = OptionSource::collection($field);

        // A collection nobody has filled yet offers nothing to check against.
        return $collection === null ? [] : [OfferedChoice::rule(
            fn(): ?array => array_column(SetupCollectionService::selectOptions($collection['key'], $collection['label'], $collection['value']), 'value') ?: null,
            $storedValue,
            $several,
        )];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $columns
     * @return array<int, string>
     */
    private static function stringRules(array $field, array $columns): array
    {
        $column = self::columnName($field);
        $definition = $column === null ? null : ($columns[$column] ?? null);

        if (! is_array($definition)) {
            return [];
        }

        $typeName = mb_strtolower((string) ($definition['type_name'] ?? ''));
        if (! in_array($typeName, ['varchar', 'char', 'character varying', 'character'], true)) {
            return [];
        }

        if (! preg_match('/\((\d+)\)/', (string) ($definition['type'] ?? ''), $matches)) {
            return ['string'];
        }

        return is_numeric($field['max'] ?? null) && (int) $field['max'] <= (int) $matches[1] ? ['string'] : ['string', 'max:' . $matches[1]];
    }

    /**
     * The model column a field binds, or null for a nested path.
     *
     * @param  array<string, mixed>  $field
     */
    private static function columnName(array $field): ?string
    {
        $name = FieldNames::of($field);

        return $name === null || str_contains($name, '.') ? null : $name;
    }
}
