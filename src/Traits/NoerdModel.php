<?php

declare(strict_types=1);

namespace Noerd\Traits;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;
use Noerd\Exceptions\DeletionBlockedException;
use Noerd\Services\TenantDeletionService;
use Throwable;

/**
 * What every tenant record is: tenant scope, the custom_attributes cast, its factory and its deletion blocker.
 */
trait NoerdModel
{
    use BelongsToTenant;
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    public static function bootNoerdModel(): void
    {
        static::deleting(function (self $model): void {
            if (TenantDeletionService::isDeleting((int) $model->getAttribute('tenant_id'))) {
                return;
            }

            $reason = $model->deletionBlocker();

            if ($reason !== null) {
                throw $model->deletionBlockedException($reason);
            }
        });
    }

    /**
     * Why the record must not be deleted, or null.
     */
    public function deletionBlocker(): ?string
    {
        return null;
    }

    public function initializeNoerdModel(): void
    {
        if (! array_key_exists('custom_attributes', $this->casts + $this->casts())) {
            $this->mergeCasts(['custom_attributes' => 'array']);
        }
    }

    /**
     * @return Factory<static>|null
     */
    protected static function newFactory(): ?Factory
    {
        $namespace = Str::beforeLast(static::class, '\\Models\\');
        $factory = $namespace . '\\Database\\Factories\\' . class_basename(static::class) . 'Factory';

        if (class_exists($factory)) {
            return $factory::new();
        }

        return static::getUseFactoryAttribute();
    }

    protected function deletionBlockedException(string $reason): Throwable
    {
        return new DeletionBlockedException($reason);
    }
}
