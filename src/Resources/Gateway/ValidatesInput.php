<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\SameValue;
use Noerd\Layout\OfferedChoice;
use Noerd\Resources\Field;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Resources\TenantRecords;

/**
 * @internal
 */
trait ValidatesInput
{
    /**
     * The validated values in the order they were sent; Laravel reorders rows with different keys.
     *
     * @param  array<array-key, mixed>  $validated
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function inInputOrder(array $validated, array $input): array
    {
        $ordered = [];

        foreach ($input as $key => $value) {
            if (array_key_exists($key, $validated)) {
                $ordered[$key] = is_array($validated[$key]) && is_array($value) ? self::inInputOrder($validated[$key], $value) : $validated[$key];
            }
        }

        return $ordered + $validated;
    }

    /**
     * A hidden name reads like one that does not exist, so nobody learns of it.
     *
     * @param  list<string>  $allowed
     */
    private static function unknownName(string $name, array $allowed): string
    {
        return __('Unknown name: :name. Allowed: :allowed.', ['name' => $name, 'allowed' => implode(', ', array_unique($allowed)) ?: '-']);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $known
     * @param  list<string>  $offered
     * @return array<string, string>
     */
    private static function unknownPaths(array $data, array $known, array $offered, string $prefix = ''): array
    {
        $errors = [];

        foreach ($data as $name => $value) {
            $path = $prefix . $name;
            $below = array_values(array_filter($known, fn(string $candidate): bool => str_starts_with($candidate, $path . '.')));

            if ($below !== [] && ! str_contains((string) $name, '.')) {
                $errors += is_array($value) && ! in_array($path, $known, true)
                    ? self::unknownPaths($value, $below, array_map(fn(string $candidate): string => Str::before(mb_substr($candidate, mb_strlen($path) + 1), '.'), $below), $path . '.')
                    : [];
            } elseif (! in_array($path, $known, true) || str_contains((string) $name, '.')) {
                $errors[$path] = self::unknownName($path, $offered);
            }
        }

        return $errors;
    }

    /**
     * A machine client that sends a field nobody takes would read a success.
     *
     * @param  array<string, mixed>  $data
     * @param  list<Field>  $fields
     *
     * @throws ValidationException
     */
    private static function refuseUndeclared(ResourceContext $context, array $data, array $fields): void
    {
        if (! $context->isMachine()) {
            return;
        }

        $names = array_map(fn(Field $field): string => $field->name, $fields);
        self::refuse(self::unknownPaths($data, $names, array_map(fn(string $name): string => Str::before($name, '.'), $names)));
    }

    /**
     * @param  array<string, string>  $errors
     *
     * @throws ValidationException
     */
    private static function refuse(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * An empty string is no value, as the HTTP middleware of an API hands it over.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if ($value === '') {
                $value = null;
            }
        });

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<mixed>>  $rules
     * @param  array<string, string>  $labels
     * @param  array<string, string>|null  $messages
     * @return array<string, mixed>
     */
    private function validate(array $data, array $rules, array $labels = [], ?array $messages = []): array
    {
        return self::inInputOrder(Validator::make($data, $rules, $messages ?? [], $labels)->validate(), $data);
    }

    /**
     * Never a record of another tenant or one the type does not offer; the stored one may stay.
     */
    private function referenceRule(string $target, mixed $stored = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($target, $stored): void {
            if ($value === null || SameValue::of($value, $stored) || ! app(ResourceRegistry::class)->has($target)) {
                return;
            }

            if (app(ResourceRegistry::class)->get($target)->findRecord(['id' => $value]) === null) {
                $fail(__('validation.exists', ['attribute' => str_replace('_', ' ', $attribute)]));
            }
        };
    }

    /**
     * The same for a relation field, whose column may have no foreign key.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function relationRule(string $modelClass, mixed $stored = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($modelClass, $stored): void {
            if ($value === null || SameValue::of($value, $stored)) {
                return;
            }

            $integerKey = (new $modelClass())->getKeyType() === 'int';

            if (! is_scalar($value) || ($integerKey && ! ctype_digit((string) $value)) || ! app(TenantRecords::class)->relatedQuery($modelClass)->whereKey($value)->exists()) {
                $fail(__('validation.exists', ['attribute' => str_replace('_', ' ', $attribute)]));
            }
        };
    }

    private function optionsRule(Field $field, mixed $stored = null): Closure
    {
        return OfferedChoice::rule(fn(): array => array_column($field->optionsFor() ?? [], 'value'), $stored, in_array($field->type(), ['map', 'list'], true));
    }
}
