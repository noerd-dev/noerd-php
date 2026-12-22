<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Noerd\Resources\Attributes\Input;
use Noerd\Resources\Field;
use Noerd\Uploads\FieldUploads;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * A method a channel calls: a model parameter is the record, a class a service, the rest is input.
 *
 * @internal
 */
final readonly class BoundMethod
{
    /** The array parameter that takes the whole validated input. */
    public const DATA = 'data';

    private const KIND_RECORD = 'record';

    private const KIND_SERVICE = 'service';

    private const KIND_DATA = 'data';

    private const KIND_INPUT = 'input';

    /**
     * @param  list<array{kind: string, name: string, type: string|null, optional: bool, default: mixed}>  $parameters
     * @param  list<Field>  $inputs
     * @param  class-string<Model>|null  $record
     */
    private function __construct(
        public string $method,
        public array $parameters,
        public array $inputs,
        public ?string $record,
        public string $returns,
    ) {}

    /**
     * @throws LogicException for a signature no channel can call
     */
    public static function of(ReflectionMethod $method): self
    {
        $at = sprintf('%s::%s()', $method->class, $method->getName());

        if (! $method->isPublic() || $method->isStatic()) {
            throw new LogicException("{$at} is called by the channels, so it must be a public method of the instance.");
        }

        $record = null;
        $parameters = [];
        $inputs = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $builtin = $type instanceof ReflectionNamedType && $type->isBuiltin() ? $type->getName() : null;
            $class = $type instanceof ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;
            $isModel = $class !== null && is_a($class, Model::class, true);
            $isValue = $class !== null && (is_subclass_of($class, BackedEnum::class) || is_a($class, DateTimeInterface::class, true) || is_a($class, UploadedFile::class, true));

            if ($isModel && ($record !== null || $type->allowsNull())) {
                throw new LogicException("{$at} takes one record, and never null.");
            }

            $kind = match (true) {
                $isModel => self::KIND_RECORD,
                $class !== null && ! $isValue => self::KIND_SERVICE,
                $builtin === 'array' && $parameter->getName() === self::DATA => self::KIND_DATA,
                default => self::KIND_INPUT,
            };

            $record = $isModel ? $class : $record;
            $parameters[] = [
                'kind' => $kind,
                'name' => Str::snake($parameter->getName()),
                'type' => $class ?? $builtin,
                'optional' => $parameter->isDefaultValueAvailable() || $type === null || $type->allowsNull(),
                'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ];

            if ($kind === self::KIND_INPUT) {
                $inputs[] = self::input($parameter, $class, $builtin);
            }
        }

        $returns = $method->getReturnType();

        return new self($method->getName(), $parameters, $inputs, $record, $returns instanceof ReflectionNamedType ? $returns->getName() : 'mixed');
    }

    public function takesData(): bool
    {
        return in_array(self::KIND_DATA, array_column($this->parameters, 'kind'), true);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return array_merge([], ...array_map(fn(Field $field): array => $field->validationRules(true), $this->inputs));
    }

    /**
     * The validated input: files resolved, then the rules of every field.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validated(array $input): array
    {
        return Validator::make(FieldUploads::resolved($input, $this->inputs), $this->rules())->validate();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<class-string, object>  $services  instances of the call, before the container's
     *
     * @throws ValidationException for an input left out that the method cannot do without
     */
    public function call(object $target, ?Model $record, array $validated, array $services = []): mixed
    {
        $arguments = array_map(fn(array $parameter): mixed => match ($parameter['kind']) {
            self::KIND_RECORD => $record,
            self::KIND_SERVICE => $services[$parameter['type']] ?? app($parameter['type']),
            self::KIND_DATA => $validated,
            default => self::value($parameter, $validated[$parameter['name']] ?? null),
        }, $this->parameters);

        return $target->{$this->method}(...$arguments);
    }

    /**
     * @param  array{kind: string, name: string, type: string|null, optional: bool, default: mixed}  $parameter
     */
    private static function value(array $parameter, mixed $value): mixed
    {
        $type = $parameter['type'];

        if ($value === null || ($value === '' && $type !== 'string')) {
            return $parameter['optional']
                ? $parameter['default']
                : throw ValidationException::withMessages([$parameter['name'] => __('validation.required', ['attribute' => str_replace('_', ' ', $parameter['name'])])]);
        }

        return match (true) {
            $type !== null && is_subclass_of($type, BackedEnum::class) => self::enumCase($type, $parameter['name'], $value),
            $type !== null && is_a($type, CarbonImmutable::class, true) => CarbonImmutable::parse($value),
            $type !== null && is_a($type, DateTimeInterface::class, true) => Carbon::parse($value),
            $type === 'int' => (int) $value,
            $type === 'float' => (float) $value,
            $type === 'bool' => filter_var($value, FILTER_VALIDATE_BOOL),
            $type === 'string' => (string) $value,
            default => $value,
        };
    }

    /**
     * Input arrives as text, so an int-backed case is looked up by the integer it spells.
     *
     * @param  class-string<BackedEnum>  $type
     *
     * @throws ValidationException
     */
    private static function enumCase(string $type, string $name, mixed $value): BackedEnum
    {
        $backing = (string) (new ReflectionEnum($type))->getBackingType();
        $key = match (true) {
            $backing === 'int' && (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) => (int) $value,
            $backing === 'string' && is_scalar($value) => (string) $value,
            default => null,
        };

        return ($key === null ? null : $type::tryFrom($key))
            ?? throw ValidationException::withMessages([$name => __('validation.in', ['attribute' => str_replace('_', ' ', $name)])]);
    }

    private static function input(ReflectionParameter $parameter, ?string $class, ?string $builtin): Field
    {
        $input = ($parameter->getAttributes(Input::class)[0] ?? null)?->newInstance() ?? new Input();
        $type = $parameter->getType();

        $spec = match (true) {
            $class !== null && is_subclass_of($class, BackedEnum::class) => ['type' => 'enum', 'values' => array_map(fn(BackedEnum $case): string => (string) $case->value, $class::cases())],
            $class !== null && is_a($class, UploadedFile::class, true) => ['type' => 'file', ...array_filter(['accept' => $input->accept, 'maxSize' => $input->maxSize])],
            $class !== null => ['type' => 'datetime'],
            $builtin === 'string' => ['type' => 'string'],
            $builtin === 'int' => ['type' => 'integer'],
            $builtin === 'float' => ['type' => 'number'],
            $builtin === 'bool' => ['type' => 'boolean'],
            $builtin === 'array' => ['type' => 'map'],
            default => ['type' => 'mixed'],
        };

        $optional = $parameter->isDefaultValueAvailable() || $type === null || $type->allowsNull();
        $spec += array_filter([
            'required' => ! $optional,
            'nullable' => $optional,
            'description' => $input->description,
            'min' => $input->min,
            'max' => $input->max,
            'format' => $input->format,
            'pattern' => $input->pattern,
            'rules' => $input->rules,
        ], fn(mixed $value): bool => $value !== null && $value !== '' && $value !== [] && $value !== false);

        return Field::fromArray(Str::snake($parameter->getName()), $spec);
    }
}
