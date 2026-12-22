<?php

declare(strict_types=1);

namespace Noerd\Services;

use InvalidArgumentException;

/**
 * Checks app-configs against `resources/schema/app-configs.json`, the schema every port of noerd shares.
 */
final class YamlSchemaService
{
    /** The kind of a file by the folder it lies in. */
    public const FOLDERS = [
        'lists' => 'list',
        'details' => 'detail',
        'dialogs' => 'dialog',
        'settings' => 'settings',
        'custom' => 'custom',
        'dashboards' => 'dashboard',
        'collections' => 'collection',
    ];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $definitions = null;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $extensions = [];

    /**
     * Add the keys a module's field types or cells read to a definition (`field`, `column`).
     *
     * @param  array<string, array<string, mixed>>  $properties
     */
    public function extend(string $definition, array $properties): void
    {
        $this->extensions[$definition] = [...$this->extensions[$definition] ?? [], ...$properties];
        $this->definitions = null;
    }

    /**
     * @return list<string>
     */
    public function kinds(): array
    {
        return [...array_values(self::FOLDERS), 'navigation', 'quick-menu'];
    }

    /**
     * The kind of a file below an `app-configs` folder, null for a file of another purpose.
     */
    public function kindOf(string $relativePath): ?string
    {
        $segments = explode('/', str_replace(DIRECTORY_SEPARATOR, '/', $relativePath));
        $name = pathinfo((string) array_pop($segments), PATHINFO_FILENAME);

        if (count($segments) === 0) {
            return $name === 'quick-menu' ? $name : null;
        }

        return count($segments) === 1 && $name === 'navigation' ? 'navigation' : self::FOLDERS[$segments[1] ?? ''] ?? null;
    }

    /**
     * The schema of one kind of file on its own, the keys of the modules included.
     *
     * @return array<string, mixed>
     */
    public function schema(string $kind): array
    {
        if (! in_array($kind, $this->kinds(), true)) {
            throw new InvalidArgumentException(sprintf('No YAML schema [%s]. The kinds are %s.', $kind, implode(', ', $this->kinds())));
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            '$ref' => "#/\$defs/{$kind}",
            '$defs' => $this->definitions(),
        ];
    }

    /**
     * @param  array<int|string, mixed>  $config
     * @return list<array{location: string, message: string}>
     */
    public function validate(string $kind, array $config): array
    {
        return $this->check($config === [] ? null : $config, ['$ref' => "#/\$defs/{$kind}"], '');
    }

    /**
     * @param  list<string>  $known
     */
    private static function hint(string $key, array $known): string
    {
        $closest = null;

        foreach ($known as $name) {
            $distance = levenshtein(mb_strtolower($key), mb_strtolower($name));

            if ($distance <= max(1, intdiv(mb_strlen($key), 4)) && ($closest === null || $distance < $closest[1])) {
                $closest = [$name, $distance];
            }
        }

        return match (true) {
            $closest !== null => ": did you mean `{$closest[0]}`?",
            default => '.',
        };
    }

    /**
     * @param  list<string>  $types
     */
    private static function hasType(mixed $value, array $types): bool
    {
        return array_any($types, fn(string $type): bool => match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            default => false,
        });
    }

    /**
     * @param  list<string>  $types
     */
    private static function typeMessage(mixed $value, array $types): string
    {
        $names = ['string' => 'a text', 'integer' => 'a whole number', 'number' => 'a number', 'boolean' => '`true` or `false`', 'null' => 'empty', 'array' => 'a list', 'object' => 'a map'];

        return sprintf('%s stands where %s is expected.', self::shown($value), implode(' or ', array_unique(array_map(fn(string $type): string => $names[$type], $types))));
    }

    private static function shown(mixed $value): string
    {
        return match (true) {
            is_array($value) => array_is_list($value) ? 'A list' : 'A map',
            is_bool($value) => $value ? '`true`' : '`false`',
            $value === null => 'An empty value',
            default => '`' . $value . '`',
        };
    }

    /**
     * @return array{location: string, message: string}
     */
    private static function issue(string $location, string $message): array
    {
        return ['location' => $location, 'message' => $message];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        if ($this->definitions === null) {
            $schema = json_decode((string) file_get_contents(__DIR__ . '/../../resources/schema/app-configs.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->definitions = $schema['$defs'];

            foreach ($this->extensions as $definition => $properties) {
                $this->definitions[$definition]['properties'] = [...$this->definitions[$definition]['properties'] ?? [], ...$properties];
            }
        }

        return $this->definitions;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<array{location: string, message: string}>
     */
    private function check(mixed $value, array $schema, string $at): array
    {
        if (isset($schema['$ref'])) {
            $schema = $this->definitions()[mb_substr($schema['$ref'], mb_strlen('#/$defs/'))];
        }

        if ($value === null && $at === '') {
            return [];
        }

        if (isset($schema['anyOf'])) {
            return $this->checkAny($value, $schema['anyOf'], $at);
        }

        if (isset($schema['enum'])) {
            return in_array($value, $schema['enum'], true) ? [] : [self::issue($at, sprintf('%s is none of `%s`.', self::shown($value), implode('`, `', $schema['enum'])))];
        }

        if (isset($schema['type']) && ! self::hasType($value, (array) $schema['type'])) {
            return [self::issue($at, self::typeMessage($value, (array) $schema['type']))];
        }

        if (is_array($value) && isset($schema['items'])) {
            return array_merge(...array_map(
                fn(int $index): array => $this->check($value[$index], $schema['items'], "{$at}[{$index}]"),
                array_keys($value),
            ));
        }

        if (is_array($value) && isset($schema['properties'])) {
            return $this->checkProperties($value, $schema, $at);
        }

        if (is_numeric($value) && ! is_string($value) && ($value < ($schema['minimum'] ?? $value) || $value > ($schema['maximum'] ?? $value))) {
            return [self::issue($at, sprintf('%s is not between %s and %s.', self::shown($value), $schema['minimum'] ?? '-∞', $schema['maximum'] ?? '∞'))];
        }

        return [];
    }

    /**
     * The issues of the alternative the value comes closest to.
     *
     * @param  list<array<string, mixed>>  $alternatives
     * @return list<array{location: string, message: string}>
     */
    private function checkAny(mixed $value, array $alternatives, string $at): array
    {
        $meant = array_filter($alternatives, fn(array $alternative): bool => self::hasType($value, (array) ($alternative['type'] ?? [])));

        if ($meant === []) {
            return [self::issue($at, self::typeMessage($value, array_merge(...array_map(fn(array $alternative): array => (array) ($alternative['type'] ?? []), $alternatives))))];
        }

        $closest = null;

        foreach ($meant as $alternative) {
            $issues = $this->check($value, $alternative, $at);

            if ($closest === null || count($issues) < count($closest)) {
                $closest = $issues;
            }
        }

        return $closest;
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @param  array<string, mixed>  $schema
     * @return list<array{location: string, message: string}>
     */
    private function checkProperties(array $value, array $schema, string $at): array
    {
        $issues = [];

        foreach ($schema['required'] ?? [] as $key) {
            if (! array_key_exists($key, $value)) {
                $issues[] = self::issue($at, "The key `{$key}` is missing.");
            }
        }

        foreach ($value as $key => $entry) {
            $location = $at === '' ? (string) $key : "{$at}.{$key}";

            if (isset($schema['properties'][$key])) {
                $issues = [...$issues, ...$this->check($entry, $schema['properties'][$key], $location)];
            } elseif (($schema['additionalProperties'] ?? true) === false) {
                $issues[] = self::issue($location, "`{$key}` is no key here" . self::hint((string) $key, array_keys($schema['properties'])));
            }
        }

        return $issues;
    }
}
