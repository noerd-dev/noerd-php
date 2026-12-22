<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use BackedEnum;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\LayoutFields;
use Noerd\Layout\FieldNames;
use Noerd\Layout\FieldRules;
use Noerd\Layout\RichTextFields;
use Noerd\Resources\Definition\DialogFields;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Uploads\FieldUploads;

/**
 * The input of a dialog, validated against its dialog YAML on the channel of the call.
 *
 * @internal
 */
final class DialogInput
{
    use ValidatesInput;

    public function __construct(private readonly ResourceLayoutResolver $layoutResolver) {}

    /**
     * @return array<string, mixed>
     */
    public function defaults(string $dialog, ResourceContext $context): array
    {
        return $this->layoutResolver->resolveDialog($dialog, $context)->defaults;
    }

    /**
     * A required field left out takes the value the dialog starts with; it is never emptied.
     *
     * @param  array<string, mixed>  $starts
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validated(string $dialog, ResourceContext $context, array $starts, array $data): array
    {
        $fields = DialogFields::forDialog($dialog, $context->channel);
        self::refuseUndeclared($context, $data, $fields);
        $layout = $this->layoutResolver->resolveDialog($dialog, $context, array_replace($starts, $data));
        $rules = $this->rules($dialog, $context);

        foreach ($layout->required as $name) {
            if (! isset($rules[$name]) || $layout->isReadonly($name)) {
                continue;
            }

            $rules[$name] = array_map(fn(mixed $rule): mixed => $rule === 'nullable' ? 'required' : $rule, $rules[$name]);
            $start = data_get($starts, $name);

            if (! blank($start) && ! Arr::has($data, $name)) {
                Arr::set($data, $name, $start instanceof BackedEnum ? $start->value : $start);
            }
        }

        return $this->validate(FieldUploads::resolved(RichTextFields::sanitized($layout->fields, $this->clean($data)), $fields), $rules, $layout->labels);
    }

    /**
     * Nothing is required here: the caller adds the required fields the dialog shows.
     *
     * @return array<string, list<mixed>>
     */
    private function rules(string $dialog, ResourceContext $context): array
    {
        $config = DialogFields::config($dialog, $context->channel);
        $rules = [];
        $referenced = [];

        foreach (DialogFields::of($config, optional: true) as $field) {
            $rules += $field->validationRules(true);

            foreach ($field->references() as $name => $target) {
                $referenced[] = $name;
                $rules[$name][] = $this->referenceRule($target);
            }

            if ($field->optionsFor() !== null) {
                $rules[$field->name][] = $this->optionsRule($field);
            }
        }

        $relationFieldRegistryService = app(RelationFieldRegistryService::class);

        LayoutFields::walk($config, function (array $layoutField) use (&$rules, $referenced, $relationFieldRegistryService): void {
            $name = FieldNames::of($layoutField);

            if ($name === null || ! isset($rules[$name])) {
                return;
            }

            foreach (FieldRules::for($layoutField) as $rule) {
                if (! in_array($rule, ['required', 'nullable'], true) && ! in_array($rule, $rules[$name], true)) {
                    $rules[$name][] = $rule;
                }
            }

            $related = $relationFieldRegistryService->get((string) ($layoutField['type'] ?? ''))?->modelClass;

            if ($related !== null && ! in_array($name, $referenced, true)) {
                $rules[$name][] = $this->relationRule($related);
            }
        });

        return $rules;
    }
}
