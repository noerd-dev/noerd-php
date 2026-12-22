<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Route;
use Noerd\Database\Factories\NoerdAppFactory;
use Noerd\Helpers\StaticConfigHelper;

/**
 * @property-read \Illuminate\Database\Eloquent\Relations\Pivot $pivot the noerd_tenant_app row (`is_hidden`, `sort_order`) when read through NoerdTenant::tenantApps()
 */
class NoerdApp extends Model
{
    /** @use HasFactory<NoerdAppFactory> */
    use HasFactory;


    protected $guarded = ['id'];

    /**
     * Whether the module providing the app is installed; noerd_apps rows may be shared by installations.
     */
    public function isInstalled(): bool
    {
        return is_string($this->route) && $this->route !== '' && Route::has($this->route);
    }

    /**
     * Case-insensitive, since historical rows hold lowercase names.
     *
     * @param  Builder<self>  $query
     * @param  array<int, string>  $names
     * @return Builder<self>
     */
    public function scopeNamedAny(Builder $query, array $names): Builder
    {
        return $query->whereIn(
            $query->getQuery()->getConnection()->raw('LOWER(name)'),
            array_map(self::normalizeName(...), $names),
        );
    }

    /**
     * @return BelongsToMany<NoerdTenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(NoerdTenant::class, 'noerd_tenant_app', 'app_id', 'tenant_id');
    }

    protected static function booted(): void
    {
        static::saved(fn() => StaticConfigHelper::flushRuntimeCaches());
        static::deleted(fn() => StaticConfigHelper::flushRuntimeCaches());
    }

    protected static function newFactory(): NoerdAppFactory
    {
        return NoerdAppFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    private static function normalizeName(string $name): string
    {
        return mb_strtolower(mb_trim($name));
    }
}
