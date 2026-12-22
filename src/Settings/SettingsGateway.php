<?php

declare(strict_types=1);

namespace Noerd\Settings;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Noerd\Helpers\SameValue;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Layout\FieldRules;
use Noerd\Layout\RichTextFields;
use Noerd\Resources\Gateway\StepRunner;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Services\TenantContextService;
use Noerd\Uploads\FieldUploads;

/**
 * Read and write settings for a person on a channel; every channel gets the same checks here.
 */
final class SettingsGateway
{
    public function __construct(
        private readonly SettingsRegistry $registry,
        private readonly ResourceLayoutResolver $layouts,
        private readonly StepRunner $stepRunner,
    ) {}

    public function permits(string $key, ResourceContext $context, bool $write): bool
    {
        $user = $context->user;

        return $user !== null
            && TenantContextService::run($context->tenantId, fn(): bool => $this->registry->get($key)->permitted($write, $user));
    }

    /**
     * The values of the form by field name; a secret reads as null.
     *
     * @return array<string, mixed>
     * @throws AuthorizationException
     */
    public function read(string $key, ResourceContext $context): array
    {
        $settings = $this->enter($key, $context, write: false);

        return TenantContextService::run($context->tenantId, fn(): array => SettingsFields::of($settings)->shown($settings->load()));
    }

    /**
     * Change the fields sent, by field name (`duplicate_fields.phone`); a field left out and an empty secret keep their value.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>  the values after the save
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function update(string $key, ResourceContext $context, array $data): array
    {
        $settings = $this->enter($key, $context, write: true);

        return $this->stepRunner->within($context, function () use ($key, $settings, $data): array {
            $fields = SettingsFields::of($settings);
            $stored = $settings->load();
            $data = array_filter($data, fn(mixed $value, string|int $name): bool => ! in_array($value, [null, ''], true) || ! $fields->isSecret((string) $name), ARRAY_FILTER_USE_BOTH);

            $data = $this->accepted($key, $fields, $data, $stored);
            $data = $this->withStoredUploads($fields, $data, $stored);

            $values = $stored;

            foreach ($data as $name => $value) {
                Arr::set($values, $name, RichTextFields::value($fields->fields[$name], $value));
            }

            $this->validate($settings, $values, $stored, array_keys($data));

            $this->stepRunner->write(fn() => $settings->save(array_intersect_key($values, Arr::undot($data))));

            return $fields->shown($settings->load());
        });
    }

    /**
     * What a client needs to fill the settings in.
     *
     * @return array{key: string, title?: string, description?: string, can_update: bool, fields: list<array<string, mixed>>}
     *
     * @throws AuthorizationException
     */
    public function describe(string $key, ResourceContext $context): array
    {
        $settings = $this->enter($key, $context, write: false);
        $canUpdate = $this->permits($key, $context, write: true);

        return TenantContextService::run($context->tenantId, function () use ($key, $settings, $canUpdate): array {
            $layout = $settings->layout();

            return array_filter([
                'key' => $key,
                'title' => isset($layout['title']) ? __((string) $layout['title']) : null,
                'description' => isset($layout['description']) ? __((string) $layout['description']) : null,
                'can_update' => $canUpdate,
                'fields' => SettingsFields::of($settings)->describe(),
            ], fn(mixed $value): bool => $value !== null);
        });
    }

    /**
     * @throws AuthorizationException
     */
    private function enter(string $key, ResourceContext $context, bool $write): Settings
    {
        $settings = $this->registry->get($key);

        if (! $context->isNested() && ! $settings->opensChannel($context->channel)) {
            throw new InvalidArgumentException("The settings [{$key}] do not exist on the channel [{$context->channel}].");
        }

        if (! $this->permits($key, $context, $write)) {
            throw new AuthorizationException();
        }

        return $settings;
    }

    /**
     * An unknown field and a changed read-only value are refused; an unchanged one may travel along.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function accepted(string $key, SettingsFields $fields, array $data, array $stored): array
    {
        $errors = [];

        foreach ($data as $name => $value) {
            $name = (string) $name;

            if (! $fields->has($name)) {
                $errors[$name] = __('The settings :key have no field :field.', ['key' => $key, 'field' => $name]);
            } elseif ($fields->isReadOnly($name)) {
                if (! SameValue::of($value, data_get($stored, $name))) {
                    $errors[$name] = __('The field :field is read-only.', ['field' => $name]);
                }

                unset($data[$name]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function withStoredUploads(SettingsFields $fields, array $data, array $stored): array
    {
        $persisted = FieldUploads::persist(Arr::undot($data), array_values($fields->fields), fn(): array => $stored);

        return collect($data)
            ->filter(fn(mixed $value, string $name): bool => Arr::has($persisted, $name))
            ->map(fn(mixed $value, string $name): mixed => Arr::get($persisted, $name))
            ->all();
    }

    /**
     * The rules of the fields sent, as far as the form shows them, and the ones of the settings class.
     *
     * @param  list<string>  $sent
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $stored
     */
    private function validate(Settings $settings, array $values, array $stored, array $sent): void
    {
        $layout = $this->layouts->ofForm($settings->layout(), $values);
        $model = new ($settings->model())();
        $columns = SchemaColumnCache::columns($model->getTable(), $model->getConnectionName());
        $rules = [];

        foreach (array_intersect_key($layout->fields, array_flip($sent)) as $name => $field) {
            $rules[$name] = FieldRules::for($field, $columns, data_get($stored, $name));
        }

        Validator::make($values, array_merge_recursive($rules, $settings->rules()), [], $layout->labels)->validate();
    }
}
