<?php

declare(strict_types=1);

namespace Noerd\Settings;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Noerd\Contracts\NamesYaml;
use Noerd\Contracts\TenantSingletonContract;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\PackageYaml;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\ResourceContext;
use Noerd\Services\ScreenAccessService;
use ReflectionClass;

/**
 * The settings of a tenant behind one settings page; the YAML names its fields like the columns of the model.
 */
abstract class Settings implements NamesYaml
{
    protected ?string $yaml = null;

    /**
     * @return class-string<Model>
     */
    abstract public function model(): string;

    /**
     * @return array<string, mixed>
     */
    public function load(): array
    {
        $tenantId = TenantHelper::requireTenantId();
        $modelClass = $this->model();
        $model = is_subclass_of($modelClass, TenantSingletonContract::class)
            ? $modelClass::forTenant($tenantId)
            : $modelClass::query()->firstOrNew(['tenant_id' => $tenantId]);

        return Arr::except($this->valuesOf($model), ['created_at', 'updated_at']);
    }

    /**
     * Further rules beyond the form, keyed like the fields of the YAML.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $values  the columns of the fields sent
     */
    public function save(array $values): void
    {
        if ($values === []) {
            return;
        }

        $tenantId = TenantHelper::requireTenantId();
        $modelClass = $this->model();
        $values = Arr::except($values, ['id', 'tenant_id', 'created_at', 'updated_at']);

        if (is_subclass_of($modelClass, TenantSingletonContract::class)) {
            $modelClass::updateForTenant($values, $tenantId);
        } else {
            $modelClass::query()->updateOrCreate(['tenant_id' => $tenantId], $values);
        }
    }

    /**
     * Whether the person may read or write the settings in the tenant of the call.
     */
    public function permitted(bool $write, NoerdUser $user): bool
    {
        $tenantId = TenantHelper::requireTenantId();
        $component = $this->yaml();

        if ($component !== null && ! app(ScreenAccessService::class)->allows(
            [app(ScreenAccessService::class)->ruleOf('settings', $component)],
            $user,
            $tenantId,
        )) {
            return false;
        }

        return $write
            ? AccessHelper::canWriteObjectAs($user, $tenantId, $this->model())
            : AccessHelper::canReadObjectAs($user, $tenantId, $this->model());
    }

    /**
     * @return list<string>
     */
    final public function channels(): array
    {
        $component = $this->yaml();

        if ($component === null) {
            return [ResourceContext::SCREEN];
        }

        $path = app(ScreenAccessService::class)->pathOf('settings', $component);

        return $path === null ? [] : ScreenChannels::of(StaticConfigHelper::parseYamlFile($path), $path);
    }

    final public function opensChannel(string $channel): bool
    {
        return in_array($channel, $this->channels(), true);
    }

    /**
     * The settings YAML, by default named after the class without `Definition`, or after the model of settings without a class.
     */
    final public function yaml(): ?string
    {
        if ($this->yaml !== null || (new ReflectionClass($this))->isAnonymous()) {
            return $this->yaml;
        }

        $class = $this instanceof ModelSettings ? $this->model() : static::class;
        $name = Str::kebab(Str::beforeLast(class_basename($class), 'Definition') ?: class_basename($class));

        return PackageYaml::component($class, 'settings', $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function layout(): array
    {
        $component = $this->yaml();

        return $component === null ? [] : StaticConfigHelper::getSettingsFields($component);
    }

    /**
     * Dates stay in the application's timezone: Eloquent serializes them in UTC, which moves a date to another day.
     *
     * @return array<string, mixed>
     */
    private function valuesOf(Model $model): array
    {
        $values = $model->toArray();

        foreach (array_intersect_key($model->getCasts(), $values) as $name => $cast) {
            $format = match ($cast) {
                'date', 'immutable_date' => 'Y-m-d',
                'datetime', 'immutable_datetime' => DATE_ATOM,
                default => null,
            };
            $value = $format === null ? null : $model->getAttribute($name);

            if ($value instanceof DateTimeInterface) {
                $values[$name] = $value->format($format);
            }
        }

        return $values;
    }
}
