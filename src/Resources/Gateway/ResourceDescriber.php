<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Layout\OptionSource;
use Noerd\Resources\Field;
use Noerd\Resources\Operation;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceChannelLimits;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\PicklistRegistryService;

/**
 * Describes a type for the gateway: its schema and the allowed values of a field.
 *
 * @internal
 */
final class ResourceDescriber
{
    public function __construct(
        private readonly ResourceRegistry $registry,
    ) {}

    /**
     * What the type is in the tenant: its fields, search, sort, filters and the operations the person may use.
     *
     * @return array<string, mixed>
     */
    public function schema(ResourceCall $call): array
    {
        $resource = $call->resource;
        $layout = $call->layout();
        $reactive = array_keys($resource->reactions());
        $fields = [];

        foreach ($call->inputFields($layout) as $field) {
            $described = $field->describe();
            $name = $field->name;

            if (in_array($name, $reactive, true)) {
                $described['reactive'] = true;
            }

            if (in_array($name, $layout->required, true)) {
                $described['required'] = true;
            }

            if ($layout->isReadonly($name)) {
                $described['read_only'] = true;
            }

            if (array_key_exists($name, $layout->defaults)) {
                $described['default'] = $layout->defaults[$name];
            }

            $shown = $layout->fields[$name] ?? [];

            if (self::offersOptions($field, $shown)) {
                $described['has_options'] = true;
            } elseif (($options = self::inlineOptions($shown)) !== [] && $field->enumValues() === []) {
                $described['values'] = array_column($options, 'value');
            }

            if (isset($layout->labels[$name])) {
                $described['label'] = $layout->labels[$name];
            }

            $fields[] = $described;
        }

        return [
            'type' => $resource->key(),
            'plural' => $resource->plural(),
            'label' => $resource->label(),
            'about' => $resource->about(),
            'operations' => array_values(array_map(
                fn(Operation $operation): string => $operation->value,
                array_filter($resource->operations(), fn(Operation $operation): bool => $call->offers($operation) && $call->permits($operation)),
            )),
            'fields' => $fields,
            'search' => $call->list()->searchColumns,
            'views' => $call->listViews(),
            'sort' => $call->sortColumns(),
            'filters' => array_map(fn(Field $filter): array => $filter->describe(), $call->listFilters()),
            'column_filters' => $call->columnFilters(),
            'actions' => array_values(array_map(
                fn(ResourceAction $action): array => [
                    'name' => $action->name,
                    'description' => $action->description,
                    'needs_record' => $action->needsRecord,
                    'kind' => $action->opensDialog() ? 'dialog' : 'direct',
                    'confirm' => $action->confirm === null ? null : __($action->confirm),
                    'fields' => array_map(fn(Field $field): array => $field->describe(), $action->fields($call->context->channel)),
                ],
                array_filter($call->actions(), fn(ResourceAction $action): bool => $call->permitsAction($action)),
            )),
        ];
    }

    public function hasOptions(ResourceCall $call): bool
    {
        $layout = $call->layout();

        return array_any(
            $call->inputFields($layout),
            fn(Field $field): bool => ! $layout->isReadonly($field->name) && self::offersOptions($field, $layout->fields[$field->name] ?? []),
        );
    }

    /**
     * The allowed values of an input field.
     *
     * @param  Closure(string, array<string, mixed>): LengthAwarePaginator<int, Model>  $listOf
     * @return list<array{value: int|string, label: string}>
     */
    public function options(ResourceCall $call, string $field, ?string $search, Closure $listOf): array
    {
        $layout = $call->layout();
        $definition = null;

        foreach ($call->inputFields($layout) as $candidate) {
            if ($candidate->name === $field) {
                $definition = $candidate;

                break;
            }
        }

        if ($definition === null) {
            throw new StepNotOfferedException("The resource [{$call->type()}] has no field [{$field}].");
        }

        if (($target = $definition->referenceType()) !== null) {
            $targetResource = $this->registry->get($target);
            $page = $listOf($target, ['search' => $search, 'per_page' => ResourceChannelLimits::maxPerPage($call->context)]);

            return array_map(
                fn(Model $record): array => ['value' => $record->getKey(), 'label' => $targetResource->title($record)],
                $page->items(),
            );
        }

        $provider = self::picklistOf($layout->fields[$field] ?? []);
        $declared = $provider === null ? $definition->optionsFor($search) : PicklistRegistryService::normalize($provider($search));

        if ($declared !== null) {
            return $declared;
        }

        if ($definition->enumValues() !== []) {
            return array_map(fn(string $value): array => ['value' => $value, 'label' => __($value)], $definition->enumValues());
        }

        return self::inlineOptions($layout->fields[$field] ?? []);
    }

    /**
     * @param  array<string, mixed>  $shown
     */
    private static function offersOptions(Field $field, array $shown): bool
    {
        return $field->referenceType() !== null || $field->hasOptions() || self::picklistOf($shown) !== null;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function picklistOf(array $field): ?callable
    {
        $name = OptionSource::picklist($field);

        return $name === null ? null : app(PicklistRegistryService::class)->get($name);
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<array{value: int|string|bool|float, label: string}>
     */
    private static function inlineOptions(array $field): array
    {
        $options = [];

        foreach (OptionSource::rows($field) ?? [] as $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : $option;

            if (is_scalar($value)) {
                $options[] = ['value' => $value, 'label' => __((string) (is_array($option) ? ($option['label'] ?? $value) : $value))];
            }
        }

        return $options;
    }
}
