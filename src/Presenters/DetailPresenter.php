<?php

declare(strict_types=1);

namespace Noerd\Presenters;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Noerd\Dashboard\DashboardCardValue;
use Noerd\Data\CountSource;
use Noerd\Data\ThemeDefinition;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\ModalPosition;
use Noerd\Helpers\StepName;
use Noerd\Helpers\ThemeHelper;
use Noerd\Layout\FieldNames;
use Noerd\Layout\FieldVisibility;
use Noerd\Layout\LayoutDefaults;
use Noerd\Layout\ListCellFormatter;
use Noerd\Layout\OptionSource;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLookup;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\CountResolverService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\ScreenAccessService;
use Noerd\Services\SetupCollectionService;
use Noerd\Services\TenantContextService;
use Noerd\Services\ThemeRegistryService;
use Noerd\Shell\HeaderToolContext;
use Noerd\Shell\ShellRegistry;
use Throwable;

/**
 * The form of one record as the client draws it: chrome, tabs, field blocks and the record.
 *
 * @internal
 */
final class DetailPresenter
{
    public const DISPLAY_THEME = 'display';

    public function __construct(
        private readonly FieldTypeRegistryService $fieldTypeRegistryService,
        private readonly ThemeRegistryService $themeRegistryService,
    ) {}

    public static function deletionBlocker(Resource $resource, Model $record): ?string
    {
        $reason = $resource->deletionBlocker($record);

        foreach (app(ResourceRegistry::class)->extensionsOf($resource->key()) as $extension) {
            $reason ??= $extension->deletionBlocker($record);
        }

        return $reason;
    }

    /**
     * The short form of a new record: only its required and `quickCreate` fields.
     *
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    public static function quickCreate(array $layout): array
    {
        $layout = self::stacked([...$layout, 'fields' => self::quickCreateFields($layout)]);
        $layout['fields'] = array_map(fn(array $field): array => [...$field, 'tab' => 1], $layout['fields']);
        $layout['tabs'] = [];
        $layout['actions'] = [];
        $layout['relations'] = [];

        return $layout;
    }

    public static function offers(Resource $resource, Operation $operation, ResourceContext $context): bool
    {
        return in_array($operation, $resource->operations(), true) && $resource->permittedFor($operation, $context);
    }

    /**
     * The lookups the person may read, by name: those of one record, else those of the type.
     *
     * @return list<string>
     */
    public static function offeredLookups(Resource $resource, ResourceContext $context, bool $ofRecord = true): array
    {
        return array_values(array_map(
            fn(ResourceLookup $lookup): string => $lookup->name,
            array_filter(app(ResourceGateway::class)->lookups($resource->key(), $context), fn(ResourceLookup $lookup): bool => $lookup->needsRecord === $ofRecord && $resource->permittedFor($lookup->permission(), $context)),
        ));
    }

    /**
     * The record in the shape its date, datetime and time controls show: `2027-01-15`, `2027-01-15T10:00`
     * (in the application's timezone) and `10:00`. Every load of a form — the first and the one after a
     * save — sends the same shape, so a control never receives a value it cannot show.
     *
     * @param  array<int, mixed>  $fields
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function inputValues(array $fields, array $record): array
    {
        LayoutFields::walk($fields, function (array $field) use (&$record): void {
            $name = FieldNames::of($field);
            $type = $field['type'] ?? null;

            if ($name === null || ! in_array($type, ['date', 'datetime', 'time'], true) || ! Arr::has($record, $name)) {
                return;
            }

            $value = data_get($record, $name);

            if ($value instanceof DateTimeInterface) {
                $value = $value->format(DATE_ATOM);
            }

            if (! is_string($value) || $value === '') {
                return;
            }

            data_set($record, $name, self::inputValue($type, $value));
        });

        return $record;
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $record
     * @param  array<string, string|null>  $urls
     * @param  (Closure(): Model)|null  $model
     * @return array<string, mixed>
     */
    public function present(Resource $resource, ResourceContext $context, array $layout, array $record, int|string|null $modelId, array $urls, bool $readOnly = false, ?Closure $model = null): array
    {
        $layout['fields'] = self::declaredFields($resource, $context, is_array($layout['fields'] ?? null) ? $layout['fields'] : []);

        if ($readOnly) {
            $layout['theme'] = self::DISPLAY_THEME;
        }

        $exists = $modelId !== null && $modelId !== '';
        $quickCreate = ! $exists && ! $readOnly && ($layout['quickCreate'] ?? false) === true;

        if ($quickCreate) {
            $layout = self::quickCreate($layout);
        }

        $reachable = $resource->reachableBy($context);
        $writable = ! $readOnly && ($layout['readOnly'] ?? false) !== true;
        $canSave = $writable && $reachable && self::offers($resource, $exists ? Operation::Update : Operation::Create, $context);
        $canDelete = $writable && $exists && $reachable && self::offers($resource, Operation::Delete, $context)
            && ($model === null || self::deletionBlocker($resource, $model()) === null);
        $theme = $layout['theme'] ??= ThemeHelper::current();
        $layout['fields'] = $this->choiceOptions(is_array($layout['fields'] ?? null) ? $layout['fields'] : [], $resource);
        $fields = $layout['fields'];

        if (! $exists) {
            $record = array_replace_recursive(self::undot(LayoutDefaults::resolve($fields)), $record);
        }

        foreach ($resource->fields() as $field) {
            // An empty map would reach the client as a list.
            if ($field->type() === 'map' && array_filter($this->writableFields($fields), fn(string $name): bool => str_starts_with($name, $field->name . '.')) !== []) {
                $record[$field->name] = (object) ($record[$field->name] ?? []);
            }
        }

        $shortcuts = [];

        if ($canSave) {
            $shortcuts['save'] = (string) config('noerd.keyboard_shortcuts.save', 'ctrl+enter');
        }

        if ($canDelete) {
            $shortcuts['delete'] = (string) config('noerd.keyboard_shortcuts.delete', 'ctrl+backspace');
        }

        return [
            'page' => [
                'id' => $resource->key() . '-' . ($exists ? $modelId : 'new'),
                'resource' => $resource->key(),
                'modelId' => $exists ? $modelId : null,
                'readOnly' => $readOnly,
                'quickCreate' => $quickCreate,
                'modalPosition' => ModalPosition::of($layout),
                'canSave' => $canSave,
                'canDelete' => $canDelete,
                ...$this->saveLabels($layout['saveLabel'] ?? null),
                'saveConfirm' => is_string($layout['saveConfirm'] ?? null) && $layout['saveConfirm'] !== '' ? __($layout['saveConfirm']) : null,
                'deleteLabel' => is_string($layout['deleteLabel'] ?? null) ? __($layout['deleteLabel']) : null,
                'deleteMessage' => __(is_string($layout['deleteMessage'] ?? null) ? $layout['deleteMessage'] : 'Are you sure you want to delete this entry?'),
                'shortcuts' => (object) $shortcuts,
                'poll' => ListPresenter::pollSeconds($layout['poll'] ?? null),
                'theme' => $theme,
                'modalTitle' => __((string) ($layout['title'] ?? '')),
                'description' => is_string($layout['description'] ?? null) && $layout['description'] !== '' ? __($layout['description']) : null,
                'actions' => $this->actions($layout, $exists ? $modelId : null, $record, $readOnly ? null : $this->offeredActions($resource, $context, $urls['action'] ?? null, $urls['dialog'] ?? null, $exists ? $model : null), $exists ? self::offeredLookups($resource, $context) : [], $urls['base'] ?? null),
                'tools' => $quickCreate ? [] : app(ShellRegistry::class)->headerTools(new HeaderToolContext(
                    HeaderToolContext::DETAIL,
                    $resource->key(),
                    $resource->detailYaml(),
                    $resource->modelClass(),
                    $exists ? $modelId : null,
                )),
            ],
            'form' => [
                'tabs' => $this->tabs($layout, $exists ? $modelId : null, $record),
                'panels' => $this->panels($layout, $exists ? $modelId : null, $record, ! $canSave),
                'relations' => $exists && $model !== null ? $this->relations($resource, $context, $layout, $model, $modelId, $record) : [],
                'fields' => $readOnly ? [] : $this->writableFields($fields),
                'currency' => CurrencyHelper::configForTenant(),
                'language' => is_string($layout['language'] ?? null) ? $layout['language'] : FormPresenter::language(),
            ],
            // An empty record is a map, never a JSON list: the client binds fields by name.
            'record' => $record === [] ? (object) [] : self::inputValues($fields, $record),
            'version' => $record['version'] ?? null,
            'urls' => Arr::except($urls, 'base'),
        ];
    }

    /**
     * The names of the fields the form sends.
     *
     * @param  array<int, mixed>  $fields
     * @return list<string>
     */
    public function writableFields(array $fields): array
    {
        $names = [];

        LayoutFields::walk($fields, function (array $field) use (&$names): void {
            $name = FieldNames::of($field);

            if ($name !== null && empty($field['readOnly'])) {
                $names[] = $name;
            }
        });

        return array_values(array_unique($names));
    }

    /**
     * The YAML `actions:` as buttons above the form; a step that cannot run now names the reason instead of a target.
     *
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $record
     * @param  array<string, array{url: string, confirm: string|null, destructive: bool, dialog: bool, unavailable?: (Closure(): ?string)|null}>|null  $offered
     * @param  list<string>  $lookups
     * @return list<array<string, mixed>>
     */
    public function actions(array $layout, int|string|null $modelId, array $record, ?array $offered = null, array $lookups = [], ?string $base = null): array
    {
        $actions = [];

        foreach (is_array($layout['actions'] ?? null) ? $layout['actions'] : [] as $action) {
            if (! is_array($action) || (! $modelId && ($action['requiresId'] ?? true) !== false)) {
                continue;
            }

            $url = null;
            $link = null;
            $unavailable = null;

            $step = isset($action['route']) ? null : StepName::of($action);

            if (is_string($action['lookup'] ?? null)) {
                $link = LinkResolver::ofLookup($action, $lookups, $base, $modelId === null ? null : (string) $modelId, ['modelId' => $modelId, 'record' => $record]);
            } elseif ($step !== null) {
                $url = $modelId ? ($offered[$step]['url'] ?? null) : null;
                $unavailable = $url === null ? null : ($offered[$step]['unavailable'] ?? null)?->__invoke();

                if ($unavailable !== null) {
                    $url = null;
                } elseif ($url !== null && ($offered[$step]['dialog'] ?? false)) {
                    $link = ['url' => $url, 'modal' => true, 'newTab' => false];
                    $url = null;
                }
            } elseif (! is_string($action['route'] ?? null) || app(ScreenAccessService::class)->allowsRoute($action['route'])) {
                $link = LinkResolver::fromYaml($action, ['modelId' => $modelId, 'record' => $record]);
            }

            if ($link === null && $url === null && $unavailable === null) {
                continue;
            }

            $confirm = $step !== null
                ? ($url !== null ? ($offered[$step]['confirm'] ?? null) : null)
                : ($action['confirm'] ?? null);

            $actions[] = [
                'label' => __((string) ($action['label'] ?? '')),
                'icon' => $action['icon'] ?? null,
                'show' => $this->conditions($action),
                'link' => $link,
                'url' => $url,
                'confirm' => ! empty($confirm) ? __((string) $confirm) : null,
                'destructive' => $step !== null && ($offered[$step]['destructive'] ?? false),
                'unavailable' => $unavailable,
            ];
        }

        return $actions;
    }

    /**
     * The relation tiles above the form of a saved record.
     *
     * @param  array<string, mixed>  $layout
     * @param  Closure(): Model  $model
     * @param  array<string, mixed>  $record
     * @return list<array{key: string, label: string, icon: string|null, count: int|null, url: string, show: list<array<string, mixed>>|null}>
     */
    public function relations(Resource $resource, ResourceContext $context, array $layout, Closure $model, int|string $modelId, array $record): array
    {
        $yaml = array_values(array_filter(is_array($layout['relations'] ?? null) ? $layout['relations'] : [], is_array(...)));

        if ($yaml === []) {
            return [];
        }

        $loaded = null;
        $recordModel = function () use (&$loaded, $model): Model {
            return $loaded ??= $model();
        };

        return TenantContextService::run($context->tenantId, function () use ($resource, $context, $yaml, $recordModel, $modelId, $record): array {
            $tiles = [];
            $screenAccessService = app(ScreenAccessService::class);
            $countResolverService = app(CountResolverService::class);

            foreach ($yaml as $tile) {
                if (is_string($tile['route'] ?? null) && Route::has($tile['route']) && ! $screenAccessService->allowsRoute($tile['route'])) {
                    continue;
                }

                $relation = is_string($tile['relation'] ?? null) ? $tile['relation'] : null;
                $source = array_key_exists('count', $tile) ? CountSource::of($tile['count']) : null;
                $entry = $this->relationTile($tile, $modelId, $record, function () use ($source, $countResolverService, $resource, $context, $modelId, $record, $relation, $recordModel): ?int {
                    if ($source !== null) {
                        $counted = $countResolverService->resolve($source, $resource->key(), $context, ['modelId' => $modelId, 'record' => $record]);

                        return is_numeric($counted) ? (int) $counted : null;
                    }

                    return $relation === null ? null : $resource->relationCount($recordModel(), $relation);
                });

                if ($entry !== null) {
                    $tiles[] = ['key' => is_string($tile['key'] ?? null) ? $tile['key'] : 'relation-' . count($tiles), ...$entry, 'show' => $this->conditions($tile)];
                }
            }

            return $tiles;
        });
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $record
     * @return list<array<string, mixed>>
     */
    public function tabs(array $layout, int|string|null $modelId, array $record): array
    {
        $tabs = [];

        foreach (is_array($layout['tabs'] ?? null) ? $layout['tabs'] : [] as $index => $tab) {
            if (! is_array($tab) || self::hidesTab($tab, $layout, $modelId)) {
                continue;
            }

            $entry = [
                'key' => 'tab-' . $index,
                'label' => __((string) ($tab['label'] ?? '')),
                'show' => $this->conditions($tab),
                'count' => $this->tabCount($tab, $modelId, $record),
            ];

            if (isset($tab['route'])) {
                $link = LinkResolver::fromYaml($tab, ['modelId' => $modelId, 'record' => $record]);

                if ($link !== null) {
                    $tabs[] = [...$entry, 'kind' => $link['modal'] ? 'embed' : 'link', 'url' => $link['url']];
                }
            } elseif (isset($tab['number'])) {
                $tabs[] = [...$entry, 'kind' => 'panel', 'number' => (int) $tab['number']];
            }
        }

        return $tabs;
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $record
     * @return list<array<string, mixed>>
     */
    public function panels(array $layout, int|string|null $modelId, array $record, bool $readonly): array
    {
        $tabs = is_array($layout['tabs'] ?? null) && $layout['tabs'] !== [] ? $layout['tabs'] : [['number' => 1]];
        $fields = is_array($layout['fields'] ?? null) ? $layout['fields'] : [];
        $panels = [];

        foreach ($tabs as $tab) {
            if (! is_array($tab) || ! isset($tab['number']) || isset($tab['route']) || self::hidesTab($tab, $layout, $modelId)) {
                continue;
            }

            $number = (int) $tab['number'];
            $panel = array_merge($layout, [
                'fields' => array_values(array_filter($fields, fn(mixed $field): bool => is_array($field) && (int) ($field['tab'] ?? 1) === $number)),
            ]);

            unset($panel['title'], $panel['description']);

            $panels[] = [
                'number' => $number,
                'show' => $this->conditions($tab),
                'block' => $this->block($panel, $modelId, $record, $readonly),
            ];
        }

        return $panels;
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function block(array $layout, int|string|null $modelId, array $record, bool $readonly): array
    {
        $theme = $this->themeRegistryService->get($layout['theme'] ?? ThemeHelper::current());
        $cols = (string) ($layout['cols'] ?? '12');
        $numbered = 0;
        $entries = [];

        foreach (is_array($layout['fields'] ?? null) ? $layout['fields'] : [] as $index => $field) {
            if (! is_array($field) || (array_key_exists('show', $field) && ! $field['show'])) {
                continue;
            }

            if (($field['type'] ?? '') === 'block') {
                $entries[] = [
                    'kind' => 'block',
                    'key' => 'block-' . $index,
                    'span' => $theme->fullWidthRows ? 'full' : (int) ($field['span'] ?? 12),
                    'show' => $this->conditions($field),
                    'block' => $this->block([
                        'title' => $field['title'] ?? null,
                        'description' => $field['description'] ?? null,
                        'fields' => $field['fields'] ?? [],
                        'cols' => $field['cols'] ?? $cols,
                        'theme' => $theme->name,
                    ], $modelId, $record, $readonly),
                ];

                continue;
            }

            if ($theme->numbersRows && ($field['type'] ?? '') !== 'spacer') {
                $numbered++;
                $field['number'] ??= $numbered;
            }

            if ($readonly) {
                $field['readOnly'] = true;
            }

            $entries[] = $this->field($field, $theme, $modelId, $record, (string) $index);
        }

        return [
            'title' => isset($layout['title']) ? __((string) $layout['title']) : null,
            'description' => isset($layout['description']) && $layout['description'] !== '' ? __((string) $layout['description']) : null,
            'theme' => $theme->name,
            'cols' => $cols,
            'fields' => $entries,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<array{path: string, value: string|null, negate: bool}>|null
     */
    public function conditions(array $entry): ?array
    {
        return FieldVisibility::conditions($entry);
    }

    /**
     * The text of the save button, or its variants by the state of the form with their fallback.
     *
     * @return array{saveLabel: string|null, saveLabels: list<array{label: string, show: list<array<string, mixed>>|null}>|null}
     */
    public function saveLabels(mixed $saveLabel): array
    {
        if (is_string($saveLabel)) {
            return ['saveLabel' => $saveLabel !== '' ? __($saveLabel) : null, 'saveLabels' => null];
        }

        $variants = [];

        foreach (is_array($saveLabel) ? $saveLabel : [] as $variant) {
            if (is_array($variant) && is_string($variant['label'] ?? null) && $variant['label'] !== '') {
                $variants[] = ['label' => __($variant['label']), 'show' => $this->conditions($variant)];
            }
        }

        $fallback = array_values(array_filter($variants, fn(array $variant): bool => $variant['show'] === null))[0]['label'] ?? null;

        return ['saveLabel' => $fallback, 'saveLabels' => $variants === [] ? null : $variants];
    }

    /**
     * Fill the options of choices without `options:` in the YAML, as strings.
     *
     * @param  array<int, mixed>  $fields
     * @return array<int, mixed>
     */
    public function choiceOptions(array $fields, ?Resource $resource = null): array
    {
        $declared = [];

        foreach ($resource?->fields() ?? [] as $field) {
            $declared[$field->name] = $field;
        }

        return LayoutFields::map($fields, function (array $field) use ($declared): array {
            if (! in_array($field['type'] ?? null, ['select', 'picklist', 'belongsToMany'], true) || OptionSource::rows($field) !== null) {
                return $field;
            }

            $picklist = OptionSource::picklist($field);
            $provider = $picklist === null ? null : app(PicklistRegistryService::class)->get($picklist);
            $name = FieldNames::of($field);

            $options = match (true) {
                $provider !== null => PicklistRegistryService::normalize($provider()),
                $name !== null && isset($declared[$name]) => $declared[$name]->optionsFor(),
                default => null,
            };

            if ($options === null) {
                return $field;
            }

            return [...$field, 'options' => array_map(fn(array $option): array => ['value' => (string) $option['value'], 'label' => $option['label']], $options)];
        });
    }

    private static function inputValue(string $type, string $value): string
    {
        if ($type === 'time') {
            return preg_match('/^\d{2}:\d{2}/', $value) === 1 ? mb_substr($value, 0, 5) : $value;
        }

        if ($type === 'date' || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value) !== 1) {
            return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? mb_substr($value, 0, 10) : $value;
        }

        // A value with an offset (`+01:00`, `Z`) is shown in the application's timezone, like the list does.
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value) === 1) {
            try {
                return CarbonImmutable::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d\TH:i');
            } catch (Throwable) {
                return $value;
            }
        }

        return str_replace(' ', 'T', mb_substr($value, 0, 16));
    }

    /**
     * The YAML selects among the declared fields, it never unlocks one.
     *
     * @param  array<int, mixed>  $fields
     * @return list<mixed>
     */
    private static function declaredFields(Resource $resource, ResourceContext $context, array $fields): array
    {
        $declared = app(ResourceGateway::class)->declaredPaths($resource->key(), $context);

        return LayoutFields::filter($fields, function (array $field) use ($declared, $resource): bool {
            $name = FieldNames::of($field);

            return $name === null || ResourceGateway::declares($declared, $name, $resource);
        });
    }

    /**
     * A tab of a saved record only, or a further one none of whose fields exists in the tenant.
     *
     * @param  array<string, mixed>  $tab
     * @param  array<string, mixed>  $layout
     */
    private static function hidesTab(array $tab, array $layout, int|string|null $modelId): bool
    {
        if (! $modelId && ($tab['requiresId'] ?? false)) {
            return true;
        }

        $number = (int) ($tab['number'] ?? 1);

        return $number > 1 && ! isset($tab['route']) && ! array_any(
            is_array($layout['fields'] ?? null) ? $layout['fields'] : [],
            fn(mixed $field): bool => is_array($field) && (int) ($field['tab'] ?? 1) === $number,
        );
    }

    /**
     * Stack the fields of a block one below the other, label above the input.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private static function stacked(array $block): array
    {
        $block['theme'] = ThemeHelper::FALLBACK_THEME;
        $block['cols'] = 12;
        $block['fields'] = array_map(
            fn(mixed $field): mixed => is_array($field) ? [
                ...(($field['type'] ?? null) === 'block' ? self::stacked($field) : $field),
                'span' => 12,
            ] : $field,
            is_array($block['fields'] ?? null) ? $block['fields'] : [],
        );

        return $block;
    }

    /**
     * @param  array<string, mixed>  $block
     * @return list<array<string, mixed>>
     */
    private static function quickCreateFields(array $block): array
    {
        $kept = [];

        foreach (is_array($block['fields'] ?? null) ? $block['fields'] : [] as $field) {
            if (! is_array($field)) {
                continue;
            }

            if (($field['required'] ?? false) === true || ($field['quickCreate'] ?? false) === true) {
                $kept[] = $field;
            } elseif (($field['type'] ?? null) === 'block' && ($fields = self::quickCreateFields($field)) !== []) {
                $kept[] = [...$field, 'fields' => $fields];
            }
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function undot(array $values): array
    {
        $nested = [];

        foreach ($values as $key => $value) {
            data_set($nested, $key, $value);
        }

        return $nested;
    }

    /**
     * The value of a field as the text a text-only theme draws.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array{format: string, text: string, phone: string}
     */
    private static function display(array $field, mixed $options, array $record): array
    {
        $type = (string) ($field['type'] ?? 'text');
        $value = is_string($field['field'] ?? null) ? data_get($record, $field['field']) : null;

        if (str_starts_with($type, 'translatable') && is_array($value)) {
            $value = $value[FormPresenter::language() ?? ''] ?? null;
        }

        $format = match ($type) {
            'currency' => 'currency',
            'checkbox' => 'boolean',
            'select', 'picklist', 'setupCollectionSelect' => 'select',
            'textarea', 'translatableTextarea' => 'multiline',
            'phone', 'email', 'date', 'time', 'number' => $type,
            'datetime' => 'datetime',
            default => 'text',
        };

        $text = match ($format) {
            'currency', 'date', 'datetime', 'time' => ListCellFormatter::format($value, ['type' => $format]),
            'boolean' => ListCellFormatter::format($value, ['type' => 'bool']),
            'select' => __(ListCellFormatter::badgeLabel($value, is_array($options) ? $options : [])),
            default => ListCellFormatter::text($value),
        };

        $phone = '';

        if ($format === 'phone') {
            $digits = (string) preg_replace('/\D+/', '', $text);
            $phone = $digits === '' ? '' : (str_starts_with(mb_trim($text), '+') ? '+' : '') . $digits;
        }

        return ['format' => $format, 'text' => $text, 'phone' => $phone];
    }

    /**
     * The actions and dialogs on one record the person may run, by name.
     *
     * @param  (Closure(): Model)|null  $model
     * @return array<string, array{url: string, confirm: string|null, destructive: bool, dialog: bool, unavailable: (Closure(): ?string)|null}>
     */
    private function offeredActions(Resource $resource, ResourceContext $context, ?string $actionTemplate, ?string $dialogTemplate = null, ?Closure $model = null): array
    {
        if ($actionTemplate === null) {
            return [];
        }

        $offered = [];
        $loaded = null;
        $record = $model === null ? null : function () use (&$loaded, $model): Model {
            return $loaded ??= $model();
        };

        foreach (app(ResourceGateway::class)->actions($resource->key(), $context) as $action) {
            $template = $action->opensDialog() ? $dialogTemplate : $actionTemplate;

            if ($template !== null && $action->needsRecord && $resource->permitsAction($action, $context)) {
                $offered[$action->name] = [
                    'url' => str_replace([':action', ':dialog'], rawurlencode($action->name), $template),
                    'confirm' => $action->confirm,
                    'destructive' => $action->destructive,
                    'dialog' => $action->opensDialog(),
                    'unavailable' => $record === null ? null : fn(): ?string => TenantContextService::run(
                        $context->tenantId,
                        fn(): ?string => $action->step($context->user)->unavailable($record()),
                    ),
                ];
            }
        }

        return $offered;
    }

    /**
     * @param  array<string, mixed>  $tab
     * @param  array<string, mixed>  $record
     */
    private function tabCount(array $tab, int|string|null $modelId, array $record): ?string
    {
        $source = $modelId === null || ! isset($tab['count']) ? null : CountSource::of($tab['count']);

        return $source === null ? null : DashboardCardValue::format(app(CountResolverService::class)->resolve(
            $source,
            null,
            ResourceContext::screen()->nested(),
            ['modelId' => $modelId, 'record' => $record],
        ));
    }

    /**
     * @param  array<string, mixed>  $tile
     * @param  array<string, mixed>  $record
     * @param  Closure(): ?int  $count
     * @return array{label: string, icon: string|null, count: int|null, url: string}|null
     */
    private function relationTile(array $tile, int|string $modelId, array $record, Closure $count): ?array
    {
        if (! is_string($tile['route'] ?? null) || $tile['route'] === '') {
            return null;
        }

        $link = LinkResolver::fromYaml(['route' => $tile['route'], 'arguments' => $tile['arguments'] ?? []], ['modelId' => $modelId, 'record' => $record]);

        if ($link === null) {
            return null;
        }

        return [
            'label' => __((string) ($tile['label'] ?? '')),
            'icon' => is_string($tile['icon'] ?? null) && $tile['icon'] !== '' ? $tile['icon'] : null,
            'count' => $count(),
            'url' => $link['url'],
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function field(array $field, ThemeDefinition $theme, int|string|null $modelId, array $record, string $index): array
    {
        $type = (string) ($field['type'] ?? '');
        $name = FieldNames::of($field);
        $field['name'] = $name;
        $field['label'] = isset($field['label']) ? __((string) $field['label']) : null;
        $highlighted = (bool) ($field['highlight'] ?? false);
        $definition = $this->fieldTypeRegistryService->get($type);
        $extra = $definition?->resolveProps($field, $record, $modelId) ?? [];
        $element = $definition === null ? 'input' : Str::afterLast($definition->target, '::');

        return [
            'kind' => 'field',
            'key' => ($name ?? $type) . '-' . $index,
            'type' => $type,
            'name' => $name,
            'theme' => $theme->name,
            'span' => $theme->fullWidthRows ? 'full' : (int) ($field['span'] ?? 3),
            'highlighted' => $highlighted,
            'show' => $this->conditions($field),
            'context' => [
                'helpText' => is_string($field['helpText'] ?? null) && mb_trim($field['helpText']) !== '' ? __($field['helpText']) : null,
                'translatable' => str_starts_with($type, 'translatable'),
                'highlighted' => $highlighted,
            ],
            'element' => $element,
            'module' => $definition !== null && str_contains($definition->target, '::') ? Str::before($definition->target, '::') : 'noerd',
            'field' => $this->enrich($field, $element, $theme, $record),
            'extra' => (object) $extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function enrich(array $field, string $element, ThemeDefinition $theme, array $record): array
    {
        $type = (string) ($field['type'] ?? '');
        $resolved = [];

        if ($type === 'setupCollectionSelect' || $element === 'setup-collection-select') {
            $collection = OptionSource::collection($field) ?? ['key' => '', 'label' => 'name', 'value' => null];
            $resolved['options'] = array_map(
                fn(array $option): array => ['value' => (string) ($option['value'] ?? ''), 'label' => $option['label']],
                SetupCollectionService::selectOptions($collection['key'], $collection['label'], $collection['value']),
            );
        }

        $rows = OptionSource::rows($field);
        unset($field['options']);

        if ($rows !== null) {
            $field['options'] = array_map(
                fn(mixed $option): mixed => is_array($option) && isset($option['label']) ? [...$option, 'label' => __((string) $option['label'])] : $option,
                $rows,
            );
        }

        $resolved['step'] = $type === 'number' && isset($field['step']) && $field['step'] !== '' ? (string) $field['step'] : null;

        if ($theme->textOnly) {
            $resolved['display'] = self::display($field, $resolved['options'] ?? $field['options'] ?? [], $record);
        }

        $field['resolved'] = $resolved;

        if (isset($field['placeholder']) && is_string($field['placeholder'])) {
            $field['placeholder'] = __($field['placeholder']);
        }

        return $field;
    }
}
