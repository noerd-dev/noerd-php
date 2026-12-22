<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\NoerdModel;

class NoerdLanguage extends Model
{
    use NoerdModel;

    /**
     * Not namespaced under `noerd.`: frontend modules read and write the same key.
     */
    public const SESSION_KEY = 'selectedLanguage';

    public const CODE_PATTERN = '/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,4})?$/';

    public const ACTIVE_OPTIONS = 'noerdActiveLanguages';

    protected $guarded = ['id'];

    /**
     * @return Collection<int, self>
     */
    public static function active(): Collection
    {
        return static::where('is_active', true)
            ->orderBy('is_default', 'desc')
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * The tenant's default language (`default` is a reserved word).
     */
    public static function defaultLanguage(): ?self
    {
        return static::where('is_default', true)->first();
    }

    /**
     * Empty while there is only one language.
     *
     * @return array<string, string>
     */
    public static function activeOptions(): array
    {
        $options = static::query()->where('is_active', true)->orderBy('is_default', 'desc')->orderBy('name')->pluck('name', 'code')->all();

        return count($options) < 2 ? [] : $options;
    }

    /**
     * @return list<string>
     */
    public static function activeCodes(): array
    {
        return static::where('is_active', true)
            ->orderBy('is_default', 'desc')
            ->orderBy('sort_order')
            ->pluck('code')
            ->toArray();
    }

    public static function defaultCode(): string
    {
        $default = static::defaultLanguage();

        return $default->code ?? 'en';
    }

    /**
     * The language the setup screens edit: the session choice, else the default.
     */
    public static function selectedCode(): string
    {
        return session(self::SESSION_KEY) ?? static::defaultCode();
    }

    /**
     * A tenant starts in English; further languages are added in Setup → Languages.
     */
    public static function ensureDefaultLanguagesForTenant(int $tenantId): void
    {
        if (static::query()->ofTenant($tenantId)->count() === 0) {
            static::create([
                'tenant_id' => $tenantId,
                'code' => 'en',
                'name' => 'English',
                'is_active' => true,
                'is_default' => true,
                'sort_order' => 0,
            ]);
        }
    }

    public function deletionBlocker(): ?string
    {
        if ($this->is_default) {
            return __('The default language cannot be deleted.');
        }

        if (static::query()->ofTenant((int) $this->tenant_id)->count() <= 1) {
            return __('The last language cannot be deleted.');
        }

        return null;
    }

    protected static function booted(): void
    {
        static::saved(function (NoerdLanguage $language): void {
            if ($language->is_default) {
                static::query()
                    ->ofTenant($language->tenant_id)
                    ->where('id', '!=', $language->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $hasDefault = static::query()
                ->ofTenant($language->tenant_id)
                ->where('is_default', true)
                ->exists();

            if (! $hasDefault) {
                $firstActive = static::query()
                    ->ofTenant($language->tenant_id)
                    ->where('is_active', true)
                    ->first();

                $firstActive?->update(['is_default' => true]);
            }
        });

        static::deleted(function (NoerdLanguage $language): void {
            if ($language->is_default) {
                $newDefault = static::query()
                    ->ofTenant($language->tenant_id)
                    ->where('is_active', true)
                    ->first();

                $newDefault?->update(['is_default' => true]);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

}
