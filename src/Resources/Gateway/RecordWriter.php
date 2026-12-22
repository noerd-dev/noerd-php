<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\SameValue;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Layout\FieldRules;
use Noerd\Layout\RelationFormSync;
use Noerd\Layout\RichTextFields;
use Noerd\Resources\Answer;
use Noerd\Resources\Field;
use Noerd\Resources\RecordAnswer;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLayout;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Uploads\FieldUploads;

/**
 * Validates and writes records for the gateway, inside one transaction.
 *
 * @internal
 */
final class RecordWriter
{
    use ValidatesInput;

    public function __construct(
        private readonly RecordReader $reader,
        private readonly StepRunner $stepRunner,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(ResourceCall $call, array $data): Model
    {
        $data = $this->clean(Arr::except($data, [ResourceGateway::VERSION]));
        $layout = $this->formOf($call, $data);
        $this->refuseUnwritten($call, $layout, $data, null);
        $data = $this->withoutEmptyOmittable($call, $layout, $data);
        $data = $this->withFiles($call, $layout, RichTextFields::sanitized($layout->fields, $data), null);
        $rules = $this->rules($call, $layout, null);

        $startValues = $this->startValues($call, $layout, $data);
        $data = $this->guardReadonly($call, $layout, $data, null, $startValues);
        $data = $this->withDefaults($data, $layout, $rules, $startValues);
        $rules = $this->withPolymorphicRules($call, $layout, $rules, $data, null);
        $rules = $this->withRelationFormRules($call, $layout, $rules, $data, null, $messages);

        $validated = $this->validate($data, $rules, $layout->labels, $messages);
        $forms = $this->relationFormData($call, $layout, $validated);
        $validated = Arr::except($validated, array_keys($call->writableRelationColumns($layout)));

        $created = DatabaseRefusal::whileWriting($call, $layout, $validated, true, fn(): Model => DB::transaction(function () use ($call, $validated, $layout, $forms): Model {
            $record = $this->finish($call, $layout, $call->resource->performCreate($validated), $validated, $forms);
            $this->readBack($call, $record);

            return $record;
        }));

        FieldUploads::discard($validated);

        return $created;
    }

    /**
     * Change only the fields that were sent.
     *
     * @param  int|string|array<string, mixed>  $identifier
     * @param  array<string, mixed>  $data
     */
    public function update(ResourceCall $call, int|string|array $identifier, array $data): Model
    {
        $record = $this->reader->find($call, $identifier);

        $data = $this->withoutEmptyWriteOnly($call, $this->clean($data));
        $version = Arr::pull($data, ResourceGateway::VERSION);
        $this->assertCurrentVersion($call, $record, $version);
        $layout = $this->formOf($call, array_replace_recursive($record->attributesToArray(), $data), $record);
        $this->assertWritable($layout);
        $this->refuseUnwritten($call, $layout, $data, $record);
        $maps = $this->partialMaps($call, $layout);
        $data = array_filter($data, fn(mixed $value, string $name): bool => $value !== null || ! isset($maps[$name]), ARRAY_FILTER_USE_BOTH);
        $data = $this->withFiles($call, $layout, RichTextFields::sanitized($layout->fields, $data), $record);
        $rules = $this->rules($call, $layout, $record);

        $data = $this->guardReadonly($call, $layout, $data, $record);
        $rules = $this->withPolymorphicRules($call, $layout, $rules, $data, $record);
        $rules = $this->withRelationFormRules($call, $layout, $rules, $data, $record, $messages);

        $validated = $this->validate($data, $rules, $layout->labels, $messages);
        $forms = $this->relationFormData($call, $layout, $validated);
        $validated = $this->withStoredKeys($call, $maps, $record, Arr::except($validated, array_keys($call->writableRelationColumns($layout))));

        $updated = DatabaseRefusal::whileWriting($call, $layout, $validated, false, fn(): Model => DB::transaction(function () use ($call, $record, $version, $validated, $layout, $forms): Model {
            $this->assertUnchangedUnderLock($call, $record, $version);

            $before = $this->reader->version($call, $record);

            $record = $this->finish($call, $layout, $call->resource->performUpdate($record, $validated), $validated, $forms);
            $this->readBack($call, $record);

            if ($before !== null && $before === $this->reader->version($call, $record) && ($forms !== [] || array_diff_key($validated, $call->tableColumns()) !== [])) {
                $this->raiseVersion($call, $record);
            }

            return $record;
        }));

        FieldUploads::discard($validated);

        return $updated;
    }

    /**
     * @param  int|string|array<string, mixed>  $identifier
     * @return array<string, mixed>|null
     */
    public function delete(ResourceCall $call, int|string|array $identifier): ?array
    {
        $record = $this->reader->find($call, $identifier);

        $reason = $call->resource->deletionBlocker($record);
        foreach ($call->extensions() as $extension) {
            $reason ??= $extension->deletionBlocker($record);
        }

        if ($reason !== null) {
            throw new ResourceRefusedException($reason);
        }

        $this->assertWritable($call->layout($record->attributesToArray(), $record));

        DatabaseRefusal::whileDeleting($call, fn() => DB::transaction(fn() => $call->resource->performDelete($record)));

        return app(RecordAnswer::class)->of($record);
    }

    /**
     * @param  int|string|array<string, mixed>|null  $identifier  the record, for a step that needs one
     * @param  array<string, mixed>  $data
     */
    public function act(ResourceCall $call, string $action, int|string|array|null $identifier, array $data): Answer
    {
        $definition = $call->action($action);

        if (! $call->permitsAction($definition)) {
            throw new AuthorizationException(__('This action is unauthorized.'));
        }

        $record = $definition->needsRecord ? $this->reader->find($call, $identifier ?? []) : null;
        $step = $definition->step($call->context->user);
        $values = $record !== null && $definition->opensDialog() ? $this->reader->values($call, $record) : [];

        return $this->stepRunner->run($step, $call->context, $record, $this->stepRunner->starts($step, $call->context, $record, $values), $data);
    }

    /**
     * Apply the reaction of the changed field without storing anything.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function preview(ResourceCall $call, array $values, string $changedField, ?Model $record = null): array
    {
        $reaction = $call->resource->reactions()[$changedField]
            ?? throw new StepNotOfferedException("Nothing follows from the field [{$changedField}] of the resource [{$call->type()}].");
        $layout = $call->layout(record: $record);
        $fields = $call->inputFields($layout);

        if ($call->context->isMachine()) {
            self::refuse($this->unknownNames($call, $layout, $fields, Arr::except($values, [ResourceGateway::VERSION]), $record === null));
        }

        $answer = $reaction($values, $record);
        $filled = [];

        foreach ($fields as $field) {
            if (! $layout->isReadonly($field->name) && Arr::has($answer, $field->name) && Arr::get($answer, $field->name) !== Arr::get($values, $field->name)) {
                Arr::set($filled, $field->name, Arr::get($answer, $field->name));
            }
        }

        return $filled;
    }

    /**
     * The keys of a JSON column a condition reads whole while the form shows only some of them.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function keysBesideTheForm(ResourceLayout $layout, array $data): array
    {
        $keys = [];

        foreach ($layout->conditions as $column) {
            $shown = array_filter($layout->shown, fn(string $name): bool => str_starts_with($name, $column . '.'));

            if ($shown === [] || ! is_array($sent = Arr::get($data, $column))) {
                continue;
            }

            foreach (array_keys(Arr::dot($sent, $column . '.')) as $path) {
                if (! array_any($shown, fn(string $name): bool => $path === $name || str_starts_with((string) $path, $name . '.'))) {
                    $keys[] = (string) $path;
                }
            }
        }

        return $keys;
    }

    /**
     * A client that sends what is not written would read a success; what it read may travel back unchanged.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function refuseUnwritten(ResourceCall $call, ResourceLayout $layout, array $data, ?Model $record): void
    {
        if (! $call->context->isMachine()) {
            return;
        }

        $fields = $call->inputFields($layout, $record);
        self::refuse($this->unknownNames($call, $layout, $fields, $data, $record === null)
            ?: $this->changedFixedValues($call, $layout, $fields, $data, $record));
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function unknownNames(ResourceCall $call, ResourceLayout $layout, array $fields, array $data, bool $creating): array
    {
        $declared = $call->declaredPaths();
        $answered = array_filter([...$layout->shown, ...$layout->scopes], fn(string $path): bool => ResourceGateway::declares($declared, $path, $call->resource));
        $read = ['id', ...$answered, ...array_map(fn(Field $field): string => $field->name, $call->resource->identifierFields())];
        $written = [];

        foreach ($fields as $field) {
            // A column the form shows by its keys takes these keys alone.
            if (! in_array($field->name, [...$layout->shown, ...$layout->conditions], true) && array_any($layout->shown, fn(string $name): bool => str_starts_with($name, $field->name . '.'))) {
                continue;
            }

            $children = $field->type() === 'object' ? $field->children() : [];
            $written = [...$written, ...($children === [] ? [$field->name] : array_map(fn(Field $child): string => $field->name . '.' . $child->name, $children))];
        }

        $offered = array_map(fn(Field $field): string => Str::before($field->name, '.'), array_filter(
            $fields,
            fn(Field $field): bool => ! $field->isReadOnly() && ! $layout->isReadonly($field->name) && ($creating || ! $field->isCreateOnly()),
        ));

        return self::unknownPaths($data, array_values(array_unique([...$read, ...$written])), $offered);
    }

    /**
     * What the type never writes and the parent of a stored record; guardReadonly() answers for what the form locks.
     *
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function changedFixedValues(ResourceCall $call, ResourceLayout $layout, array $fields, array $data, ?Model $record): array
    {
        $fixed = ['id' => false];

        foreach ($fields as $field) {
            if ($field->isReadOnly() || ($record !== null && $field->isCreateOnly())) {
                $fixed[$field->name] = $field->isWriteOnly();
            }
        }

        $fixed += $record === null ? [] : array_fill_keys(array_diff($layout->scopes, array_map(fn(Field $field): string => $field->name, $fields)), false);
        $fixed += array_fill_keys(self::keysBesideTheForm($layout, $data), false);
        $fixed = array_filter($fixed, fn(string $name): bool => Arr::has($data, $name), ARRAY_FILTER_USE_KEY);

        if ($fixed === []) {
            return [];
        }

        $held = $record === null
            ? array_replace_recursive($layout->defaults, $this->startValues($call, $layout, $data))
            : $this->clean($this->reader->values($call, $record));
        $errors = [];

        foreach ($fixed as $name => $isWriteOnly) {
            $sent = Arr::get($data, $name);

            // A write-only value is never compared, or the answer would tell whether it was guessed.
            if (($record === null && $sent === null) || (! $isWriteOnly && SameValue::of($sent, Arr::get($held, $name)))) {
                continue;
            }

            $errors[$name] = $this->unchangeable($layout, $name);
        }

        return $errors;
    }

    private function unchangeable(ResourceLayout $layout, string $name): string
    {
        return __('The :attribute field cannot be changed.', ['attribute' => $layout->labels[$name] ?? str_replace('_', ' ', last(explode('.', $name)))]);
    }

    /**
     * Images are stored in the media library, files reach the resource as uploads.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withFiles(ResourceCall $call, ResourceLayout $layout, array $data, ?Model $record): array
    {
        $data = FieldUploads::persist($data, array_values($layout->fields), fn(): array => $record === null
            ? [...$layout->defaults, ...$this->startValues($call, $layout, $data)]
            : $this->reader->values($call, $record));

        return FieldUploads::resolved($data, $call->inputFields($layout, $record));
    }

    /**
     * A write-only field reads as null, so an empty value keeps the stored one.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutEmptyWriteOnly(ResourceCall $call, array $data): array
    {
        foreach ($call->resource->fields() as $field) {
            if ($field->isWriteOnly() && Arr::has($data, $field->name) && in_array(Arr::get($data, $field->name), [null, ''], true)) {
                Arr::forget($data, $field->name);
            }
        }

        return $data;
    }

    /**
     * A new record leaves an empty omittable value to its start value or the default of the table.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutEmptyOmittable(ResourceCall $call, ResourceLayout $layout, array $data): array
    {
        foreach ($call->inputFields($layout) as $field) {
            if ($field->isOmittable() && Arr::has($data, $field->name) && Arr::get($data, $field->name) === null) {
                Arr::forget($data, $field->name);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, array<string, mixed>>  $forms
     */
    private function finish(ResourceCall $call, ResourceLayout $layout, Model $record, array $validated, array $forms): Model
    {
        $definitions = $call->relationForms();
        $writable = $call->writableRelationColumns($layout);

        foreach ($forms as $relation => $data) {
            if (isset($definitions[$relation])) {
                RelationFormSync::persist($record, $definitions[$relation], $data, array_map(fn(Field $field): string => $field->name, $writable[$relation] ?? []));
            }
        }

        foreach ($call->extensions() as $extension) {
            $extension->saved($record, $validated);
        }

        return $record;
    }

    /**
     * Take over the row as the database holds it, so the version of a written record is the one the next read answers.
     */
    private function readBack(ResourceCall $call, Model $record): void
    {
        $stored = $call->resource->newQuery()->whereKey($record->getKey())->first();

        if ($stored instanceof Model) {
            $record->setRawAttributes([...$record->getAttributes(), ...$stored->getRawOriginal()], true);
        }
    }

    /**
     * What was stored outside the table of the record changes its version too, even twice within a second.
     */
    private function raiseVersion(ResourceCall $call, Model $record): void
    {
        $column = (string) $record->getUpdatedAtColumn();
        $next = Carbon::parse($record->getAttribute($column))->addSecond();

        $record->setAttribute($column, $next->max(Carbon::now()));
        $record->saveQuietly();
        $this->readBack($call, $record);
    }

    /**
     * The JSON columns the form shows only in part, with the paths it shows.
     *
     * @return array<string, list<string>>
     */
    private function partialMaps(ResourceCall $call, ResourceLayout $layout): array
    {
        $maps = [];

        foreach ($call->declaredFields() as $field) {
            if ($field->type() !== 'map' || $field->name === 'custom_attributes' || isset($layout->fields[$field->name])) {
                continue;
            }

            $paths = array_values(array_filter(array_keys($layout->fields), fn(string $name): bool => str_starts_with($name, $field->name . '.')));

            if ($paths !== []) {
                $maps[$field->name] = $paths;
            }
        }

        // A resource may declare the keys of a JSON column as fields of their own.
        foreach (array_keys($layout->fields) as $name) {
            $column = Str::before((string) $name, '.');

            if ($column !== $name && $column !== 'custom_attributes' && ! isset($layout->fields[$column]) && array_key_exists($column, $call->tableColumns())
                && ! in_array($name, $maps[$column] ?? [], true)) {
                $maps[$column][] = (string) $name;
            }
        }

        return $maps;
    }

    /**
     * What was not sent of a JSON column keeps its stored value.
     *
     * @param  array<string, list<string>>  $maps
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withStoredKeys(ResourceCall $call, array $maps, Model $record, array $validated): array
    {
        foreach (array_intersect_key($maps, $validated) as $map => $paths) {
            $merged = [$map => json_decode((string) json_encode($call->resource->currentValue($record, $map)), true) ?: []];

            foreach ($paths as $path) {
                if (Arr::has($validated, $path)) {
                    Arr::set($merged, $path, Arr::get($validated, $path));
                }
            }

            $validated[$map] = $merged[$map];
        }

        return $validated;
    }

    /**
     * @throws AuthorizationException
     */
    private function assertWritable(ResourceLayout $layout): void
    {
        if ($layout->readOnly) {
            throw new AuthorizationException(__('This action is unauthorized.'));
        }
    }

    /**
     * On an update a required field may be left out, never emptied.
     *
     * @param  Model|null  $record  the record an update changes, null for a create
     * @return array<string, list<mixed>>
     */
    private function rules(ResourceCall $call, ResourceLayout $layout, ?Model $record): array
    {
        $resource = $call->resource;
        $creating = $record === null;
        $rules = [];
        $referenced = [];

        foreach ($call->inputFields($layout, $record) as $field) {
            if ($field->isReadOnly() || (! $creating && $field->isCreateOnly())) {
                continue;
            }

            $rules += $field->validationRules($creating);

            foreach ($field->references() as $name => $target) {
                $referenced[] = $name;
                $rules[$name][] = $this->referenceRule($target, $record instanceof Model && ! str_contains($name, '.') ? $resource->currentValue($record, $name) : null);
            }

            if ($field->optionsFor() !== null) {
                $rules[$field->name][] = $this->optionsRule($field, $record instanceof Model ? $resource->currentValue($record, $field->name) : null);
            }
        }

        foreach ($this->partialMaps($call, $layout) as $map => $paths) {
            foreach (isset($rules[$map]) ? $paths : [] as $path) {
                $rules[$path] ??= [...($creating ? [] : ['sometimes']), 'nullable'];
            }
        }

        $columns = $call->tableColumns();
        $storedRecord = $record instanceof Model ? $record->attributesToArray() : [];

        foreach ($layout->fields as $name => $layoutField) {
            if (! isset($rules[$name])) {
                continue;
            }

            $stored = $record instanceof Model ? $resource->currentValue($record, $name) : null;
            // The rules of a custom attribute came with its input field.
            $fieldRules = str_starts_with($name, 'custom_attributes.') ? [] : FieldRules::for($layoutField, $columns, $stored, $storedRecord);

            foreach ($fieldRules as $rule) {
                if (! in_array($rule, ['required', 'nullable'], true)) {
                    $rules[$name][] = $rule;
                }
            }

            $related = app(RelationFieldRegistryService::class)->get((string) ($layoutField['type'] ?? ''))?->modelClass;

            if ($related !== null && ! in_array($name, $referenced, true) && ! $layout->isReadonly($name)) {
                $rules[$name][] = $this->relationRule($related, $stored);
            }
        }

        foreach ($layout->required as $name) {
            if (isset($rules[$name]) && ! $layout->isReadonly($name)) {
                $rules[$name] = array_values(array_map(
                    fn(mixed $rule): mixed => in_array($rule, ['nullable', 'filled'], true) ? 'required' : $rule,
                    $rules[$name],
                ));
            }
        }

        return $rules;
    }

    /**
     * The id of a polymorphic relation names a record of the type chosen beside it, whichever of the two was sent.
     *
     * @param  array<string, list<mixed>>  $rules
     * @param  array<string, mixed>  $data
     * @return array<string, list<mixed>>
     */
    private function withPolymorphicRules(ResourceCall $call, ResourceLayout $layout, array $rules, array $data, ?Model $record): array
    {
        $registry = app(RelationFieldRegistryService::class);

        foreach ($layout->fields as $name => $field) {
            $type = (string) ($field['type'] ?? '');
            $typeField = (string) ($field['typeField'] ?? '');

            if (! $registry->isPolymorphic($type) || $typeField === '') {
                continue;
            }

            $stored = fn(string $path): mixed => $record instanceof Model ? $call->resource->currentValue($record, $path) : null;
            $id = Arr::has($data, $name) ? Arr::get($data, $name) : $stored($name);
            $chosen = Arr::has($data, $typeField) ? Arr::get($data, $typeField) : $stored($typeField);
            $sent = Arr::has($data, $name) ? $name : $typeField;

            if ($id === null || ! isset($rules[$sent]) || (SameValue::of($id, $stored($name)) && SameValue::of($chosen, $stored($typeField)))) {
                continue;
            }

            $related = $registry->polymorphicTarget($type, (string) $chosen)?->modelClass;
            $rules[$sent][] = $related === null
                ? fn(string $attribute, mixed $value, Closure $fail) => $fail(__('validation.exists', ['attribute' => str_replace('_', ' ', $attribute)]))
                : fn(string $attribute, mixed $value, Closure $fail) => $this->relationRule($related)($attribute, $id, $fail);
        }

        return $rules;
    }

    /**
     * @param  array<string, list<mixed>>  $rules
     * @param  array<string, mixed>  $data
     * @param  array<string, string>|null  $messages
     * @param-out  array<string, string>  $messages
     * @return array<string, list<mixed>>
     */
    private function withRelationFormRules(ResourceCall $call, ResourceLayout $layout, array $rules, array $data, ?Model $record, ?array &$messages): array
    {
        $messages = [];
        $writable = $call->writableRelationColumns($layout);

        foreach ($call->relationForms() as $key => $definition) {
            if (! isset($rules[$key], $writable[$key]) || ! is_array($data[$key] ?? null)
                || ! RelationFormSync::hasFormData($definition, $data[$key], array_map(fn(Field $field): string => $field->name, $writable[$key]))) {
                continue;
            }

            $target = $this->relationFormTarget($call, $definition->relation, $record);

            if ($target !== null) {
                $this->authorizeRelatedWrite($call, $target['model'], $target['exists']);

                if (! $target['exists'] && $definition->persistUsing === null) {
                    $rules = $this->withRequiredRelatedColumns($target['model'], $key, $writable[$key], $rules);
                }
            }

            foreach ($definition->rules as $name => $fieldRules) {
                $rules[$key . '.' . $name] = [...($rules[$key . '.' . $name] ?? []), ...(array) $fieldRules];
            }

            foreach ($definition->messages as $messageKey => $message) {
                $messages[$key . '.' . $messageKey] = $message;
            }
        }

        return $rules;
    }

    /**
     * The model a relation form writes and whether its record exists already, or null for a form without an Eloquent relation.
     *
     * @return array{model: class-string<Model>, exists: bool}|null
     */
    private function relationFormTarget(ResourceCall $call, string $relation, ?Model $record): ?array
    {
        $modelClass = $call->resource->modelClass();
        $owner = $record ?? new $modelClass();

        if (! method_exists($owner, $relation) && $owner->relationResolver($owner::class, $relation) === null) {
            return null;
        }

        $instance = $owner->{$relation}();

        if (! $instance instanceof Relation) {
            return null;
        }

        $exists = $instance instanceof BelongsTo
            ? $owner->getAttribute($instance->getForeignKeyName()) !== null && $instance->exists()
            : $owner->exists && $instance->exists();

        return ['model' => $instance->getRelated()::class, 'exists' => $exists];
    }

    /**
     * A relation form writes its record only for a person who may create or change records of its type.
     *
     * @param  class-string<Model>  $modelClass
     *
     * @throws AuthorizationException
     */
    private function authorizeRelatedWrite(ResourceCall $call, string $modelClass, bool $exists): void
    {
        $user = $call->context->user;
        $allowed = $user !== null && ($exists
            ? AccessHelper::canWriteObjectAs($user, $call->context->tenantId, $modelClass)
            : AccessHelper::canCreateObjectAs($user, $call->context->tenantId, $modelClass));

        if (! $allowed) {
            throw new AuthorizationException(__('This action is unauthorized.'));
        }
    }

    /**
     * A new related record needs the columns of its table that take no empty value, so a missing one is refused, not a database error.
     *
     * @param  class-string<Model>  $modelClass
     * @param  list<Field>  $columns
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, list<mixed>>
     */
    private function withRequiredRelatedColumns(string $modelClass, string $key, array $columns, array $rules): array
    {
        $related = new $modelClass();
        $specs = SchemaColumnCache::columns($related->getTable(), $related->getConnectionName());

        foreach ($columns as $column) {
            $spec = $specs[$column->name] ?? null;

            if ($spec === null || $spec['nullable'] || ($spec['default'] ?? null) !== null || ($spec['auto_increment'] ?? false)
                || array_key_exists($column->name, $related->getAttributes())) {
                continue;
            }

            $path = "{$key}.{$column->name}";
            $rules[$path] = ['required', ...array_values(array_filter($rules[$path] ?? [], fn(mixed $rule): bool => ! in_array($rule, ['nullable', 'sometimes', 'filled'], true)))];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, array<string, mixed>>
     */
    private function relationFormData(ResourceCall $call, ResourceLayout $layout, array $validated): array
    {
        $forms = [];

        foreach (array_keys($call->writableRelationColumns($layout)) as $relation) {
            if (is_array($validated[$relation] ?? null)) {
                $forms[$relation] = $validated[$relation];
            }
        }

        return $forms;
    }

    /**
     * Only what a form shows is written, so a resource without a form is written by no channel.
     *
     * @param  array<string, mixed>  $state
     */
    private function formOf(ResourceCall $call, array $state, ?Model $record = null): ResourceLayout
    {
        $layout = $call->layout($state, $record);

        if (! $layout->exists) {
            throw new ResourceRefusedException(__('The :record has no form to write it with.', ['record' => $call->resource->label()]));
        }

        return $layout;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<mixed>>  $rules
     * @param  array<string, mixed>  $resourceDefaults
     * @return array<string, mixed>
     */
    private function withDefaults(array $data, ResourceLayout $layout, array $rules, array $resourceDefaults = []): array
    {
        // A value sent as null was cleared on purpose; only a YAML default fills it again.
        foreach ($resourceDefaults as $name => $value) {
            if (isset($rules[$name]) && data_get($data, $name, $this) === $this) {
                data_set($data, $name, $value);
            }
        }

        foreach ($layout->defaults as $name => $value) {
            if (isset($rules[$name]) && data_get($data, $name) === null) {
                data_set($data, $name, $value);
            }
        }

        return $data;
    }

    /**
     * The resource never sees a read-only value that was sent, or a start value repeating it would let it through.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function startValues(ResourceCall $call, ResourceLayout $layout, array $data): array
    {
        return $call->resource->defaults(Arr::except($data, array_diff($this->readonlyNames($call, $layout), $layout->scopes)));
    }

    /**
     * @return list<string>
     */
    private function readonlyNames(ResourceCall $call, ResourceLayout $layout): array
    {
        $writable = $call->writableRelationColumns($layout);

        $readonly = $layout->readonly;
        foreach (array_keys($layout->fields) as $name) {
            $relationColumn = $call->resource->relationColumnOf((string) $name);

            if ($relationColumn !== null && ! in_array($relationColumn[1], array_map(fn(Field $field): string => $field->name, $writable[$relationColumn[0]] ?? []), true)) {
                $readonly[] = (string) $name;
            }
        }

        return array_values(array_unique($readonly));
    }

    /**
     * A changed read-only value is refused, an unchanged one is not written again.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $startValues  what the resource starts a new record with
     * @return array<string, mixed>
     */
    private function guardReadonly(ResourceCall $call, ResourceLayout $layout, array $data, ?Model $record, array $startValues = []): array
    {
        $resource = $call->resource;
        $errors = [];

        $typeReadonly = array_map(fn(Field $field): string => $field->name, array_filter($call->declaredFields(), fn(Field $field): bool => $field->isReadOnly()));

        foreach ($this->readonlyNames($call, $layout) as $name) {
            if (! Arr::has($data, $name)) {
                continue;
            }

            if (in_array($name, $typeReadonly, true)) {
                Arr::forget($data, $name);

                continue;
            }

            $sent = data_get($data, $name);

            // An empty value of a new record counts as not sent, so its start value fills it.
            if (! $record instanceof Model && $sent === null) {
                Arr::forget($data, $name);

                continue;
            }

            $held = $record instanceof Model
                ? $resource->currentValue($record, $name)
                : ($startValues[$name] ?? data_get($startValues, $name) ?? $layout->defaults[$name] ?? null);

            if (SameValue::of($sent, $held)) {
                if ($record instanceof Model) {
                    Arr::forget($data, $name);
                }

                continue;
            }

            $errors[$name] = $this->unchangeable($layout, $name);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }

    /**
     * Without a version the last writer wins.
     */
    private function assertCurrentVersion(ResourceCall $call, Model $record, mixed $sent): void
    {
        if ($sent === null || ($current = $this->reader->version($call, $record)) === null) {
            return;
        }

        if (! is_string($sent) || ! hash_equals($current, $sent)) {
            throw ResourceRefusedException::conflict();
        }
    }

    /**
     * Lock the row so a second writer of the same version waits for the first commit.
     */
    private function assertUnchangedUnderLock(ResourceCall $call, Model $record, mixed $sent): void
    {
        if ($sent === null || $this->reader->version($call, $record) === null) {
            return;
        }

        $locked = $call->resource->newQuery()->whereKey($record->getKey())->lockForUpdate()->first();

        if (! $locked instanceof Model) {
            throw (new ModelNotFoundException())->setModel($call->resource->modelClass(), [$record->getKey()]);
        }

        $this->assertCurrentVersion($call, $locked, $sent);
    }
}
