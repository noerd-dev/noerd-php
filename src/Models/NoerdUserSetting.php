<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Noerd\Database\Factories\NoerdUserSettingFactory;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\TenantHelper;

class NoerdUserSetting extends Model
{
    /** @use HasFactory<NoerdUserSettingFactory> */
    use HasFactory;


    protected $guarded = ['id'];

    /**
     * @return BelongsTo<NoerdUser, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(NoerdUser::class, 'user_id', 'id');
    }

    protected static function booted(): void
    {
        // The formatting locale is memoized per request, so a change must reach the next format call.
        static::saved(static function (): void {
            FormatHelper::clearCache();
            TenantHelper::clearCache();
        });
        static::deleted(static function (): void {
            FormatHelper::clearCache();
            TenantHelper::clearCache();
        });
    }

    protected static function newFactory(): NoerdUserSettingFactory
    {
        return NoerdUserSettingFactory::new();
    }
}
