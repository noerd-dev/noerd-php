<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Noerd\Contracts\TenantSingletonContract;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Traits\NoerdModel;
use Noerd\Traits\TenantSingleton;

class NoerdSettings extends Model implements TenantSingletonContract
{
    use NoerdModel;
    use TenantSingleton {
        forTenant as forTenantOrDefaults;
    }


    protected $guarded = ['id'];

    /**
     * Never throws: formatting runs for guests too, and without a tenant this is an empty instance.
     */
    public static function forTenant(?int $tenantId = null): static
    {
        $tenantId ??= TenantHelper::currentTenantId();

        if ($tenantId === null) {
            return static::query()->newModelInstance();
        }

        return static::forTenantOrDefaults($tenantId);
    }

    public static function clearCache(): void
    {
        static::forgetTenantSingletons();
    }

    /**
     * The active setup languages of the selected tenant, default first, never empty.
     *
     * @return array<string, string>
     */
    public static function userLanguageOptions(): array
    {
        $options = NoerdLanguage::active()->pluck('name', 'code')->toArray();

        if ($options === []) {
            $code = NoerdLanguage::defaultCode();
            $options = [$code => $code];
        }

        return $options;
    }

    /**
     * System Settings → Default Language while it is active, else the tenant's default setup language.
     */
    public static function defaultUserLanguage(): string
    {
        $configured = static::forTenant()->default_language;
        $options = static::userLanguageOptions();

        if (is_string($configured) && array_key_exists($configured, $options)) {
            return $configured;
        }

        $fallback = NoerdLanguage::defaultCode();

        return array_key_exists($fallback, $options) ? $fallback : (string) array_key_first($options);
    }

    /**
     * @return BelongsTo<NoerdTenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(NoerdTenant::class, 'tenant_id', 'id');
    }

    protected static function booted(): void
    {
        // Every derived memo goes too, so a save is visible in the same request.
        static::saved(static function (): void {
            self::flushDerivedCaches();
        });
        static::deleted(static function (): void {
            self::flushDerivedCaches();
        });
    }

    private static function flushDerivedCaches(): void
    {
        self::clearCache();
        FormatHelper::clearCache();
    }
}
