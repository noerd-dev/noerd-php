<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Noerd\Database\Factories\NoerdLoginFactory;

/**
 * One immutable row per successful sign-in on the noerd guard.
 */
class NoerdLogin extends Model
{
    /** @use HasFactory<NoerdLoginFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<NoerdUser, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(NoerdUser::class, 'user_id');
    }

    /**
     * Only the sign-ins of the person, not those of an administrator acting as them.
     *
     * @param  Builder<NoerdLogin>  $query
     */
    public function scopeWithoutImpersonations(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('impersonated_by_id'));
    }

    protected static function newFactory(): NoerdLoginFactory
    {
        return NoerdLoginFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'remember' => 'boolean',
        ];
    }
}
