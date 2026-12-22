<?php

declare(strict_types=1);

namespace Noerd\Models;

use Closure;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use InvalidArgumentException;
use Noerd\Database\Factories\NoerdTenantFactory;
use Noerd\Enums\Profile;
use Noerd\Events\TenantAppAssigned;
use Noerd\Events\TenantCreated;
use Noerd\Events\TenantMemberRemoved;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Services\DefaultCountriesService;
use Noerd\Services\ProfileRegistryService;
use Noerd\Services\TenantContextService;

/**
 * Extends Authenticatable because frontend modules may sign a tenant in.
 *
 * @property-read \Illuminate\Database\Eloquent\Relations\Pivot $pivot
 */
class NoerdTenant extends Authenticatable
{
    /** @use HasFactory<NoerdTenantFactory> */
    use HasFactory;
    use Notifiable;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $hidden = [
        'remember_token',
        'created_at',
        'updated_at',
    ];

    /**
     * @return BelongsToMany<NoerdUser, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(NoerdUser::class, 'noerd_tenant_user', 'tenant_id', 'user_id')->withPivot('profile_key');
    }

    /**
     * Make the account a member, its first tenant its selection; false when it already is one.
     *
     * @throws InvalidArgumentException
     */
    public function addMember(NoerdUser $user, ?string $profileKey): bool
    {
        $this->assertProfileKey($profileKey);

        $relation = $this->users();

        if ($relation->newPivotStatementForId($user->getKey())->exists()) {
            return false;
        }

        $relation->attach($user->getKey(), ['profile_key' => $profileKey]);
        $this->forgetMemberships($user);

        if ($user->userSetting()->value('selected_tenant_id') === null) {
            $user->setting->update(['selected_tenant_id' => $this->getKey()]);
        }

        return true;
    }

    /**
     * Change the profile of a member; false when the account is no member.
     *
     * @throws InvalidArgumentException
     */
    public function setMemberProfile(NoerdUser $user, ?string $profileKey): bool
    {
        $this->assertProfileKey($profileKey);

        $relation = $this->users();

        if (! $relation->newPivotStatementForId($user->getKey())->exists()) {
            return false;
        }

        $relation->updateExistingPivot($user->getKey(), ['profile_key' => $profileKey]);
        $this->forgetMemberships($user);

        return true;
    }

    public function isLastAdmin(NoerdUser $user): bool
    {
        $admins = $this->users()->wherePivot('profile_key', Profile::Admin->value);

        return (clone $admins)->whereKey($user->getKey())->exists()
            && ! $admins->whereKeyNot($user->getKey())->exists();
    }

    /**
     * Whether giving the account $profileKey, or with null removing it, leaves no administrator.
     */
    public function wouldLoseLastAdmin(NoerdUser $user, ?string $profileKey = null): bool
    {
        return $profileKey !== Profile::Admin->value && $this->isLastAdmin($user);
    }

    /**
     * End the membership; another tenant of the account takes over as its selection, the account stays.
     */
    public function removeMember(NoerdUser $user): bool
    {
        if ($this->users()->detach($user->getKey()) === 0) {
            return false;
        }

        $this->forgetMemberships($user);
        $this->replaceSelection($user);

        $this->inContext(fn() => TenantMemberRemoved::dispatch((int) $this->getKey(), (int) $user->getKey()));

        return true;
    }

    /**
     * @return BelongsToMany<NoerdApp, $this>
     */
    public function tenantApps(): BelongsToMany
    {
        return $this->belongsToMany(NoerdApp::class, 'noerd_tenant_app', 'tenant_id', 'app_id')
            ->withPivot('is_hidden', 'sort_order')
            ->where('is_active', true)
            ->orderByPivot('sort_order');
    }

    /**
     * Give this tenant an app by row, id or name; an unknown name throws, an unknown id returns false.
     *
     * @param  array{is_hidden?: bool, sort_order?: int}  $pivot
     *
     * @throws InvalidArgumentException
     */
    public function assignApp(NoerdApp|int|string $app, array $pivot = []): bool
    {
        $tenantApp = $this->resolveTenantApp($app);

        if (! $tenantApp instanceof NoerdApp) {
            return false;
        }

        $relation = $this->tenantApps();

        if ($relation->newPivotStatementForId($tenantApp->getKey())->exists()) {
            return false;
        }

        if (! array_key_exists('sort_order', $pivot)) {
            $pivot['sort_order'] = ((int) $relation->newPivotStatement()->where('tenant_id', $this->getKey())->max('sort_order')) + 1;
        }

        $relation->attach($tenantApp->getKey(), $pivot);
        $this->unsetRelation('tenantApps');

        $this->inContext(fn() => TenantAppAssigned::dispatch((int) $this->getKey(), (string) $tenantApp->name));

        return true;
    }

    /**
     * Take an app away from this tenant; module data is never deleted here.
     *
     * @throws InvalidArgumentException
     */
    public function removeApp(NoerdApp|int|string $app): bool
    {
        $tenantApp = $this->resolveTenantApp($app);

        if (! $tenantApp instanceof NoerdApp) {
            return false;
        }

        if ($this->tenantApps()->detach($tenantApp->getKey()) === 0) {
            return false;
        }

        $this->unsetRelation('tenantApps');

        return true;
    }

    /**
     * Seed a new tenant's defaults inside its own context: their model hooks query scoped relations.
     */
    protected static function booted(): void
    {
        static::created(function (NoerdTenant $tenant): void {
            TenantContextService::run($tenant->id, function () use ($tenant): void {
                NoerdLanguage::ensureDefaultLanguagesForTenant($tenant->id);
                DefaultCountriesService::ensureForTenant($tenant->id);
                TenantCreated::dispatch((int) $tenant->id);
            });
        });
    }

    protected static function newFactory(): NoerdTenantFactory
    {
        return NoerdTenantFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
        ];
    }

    /**
     * Fire tenant events inside the tenant's context, queued listeners included.
     *
     * @param  Closure(): void  $dispatch
     */
    private function inContext(Closure $dispatch): void
    {
        TenantContextService::run((int) $this->getKey(), $dispatch);
    }

    /**
     * @throws InvalidArgumentException when no app carries the given name
     */
    private function resolveTenantApp(NoerdApp|int|string $app): ?NoerdApp
    {
        return match (true) {
            $app instanceof NoerdApp => $app,
            is_int($app) => NoerdApp::query()->find($app),
            default => NoerdApp::query()->namedAny([$app])->first()
                ?? throw new InvalidArgumentException("Unknown tenant app [{$app}]."),
        };
    }

    private function assertProfileKey(?string $profileKey): void
    {
        if ($profileKey !== null && ! app(ProfileRegistryService::class)->has($profileKey)) {
            throw new InvalidArgumentException("Unknown profile [{$profileKey}].");
        }
    }

    /**
     * Select another tenant of the account instead of this one.
     */
    private function replaceSelection(NoerdUser $user): void
    {
        $tenantId = (int) $this->getKey();
        $signedIn = NoerdAuth::user();
        $selectedHere = $signedIn !== null && $signedIn->is($user) && TenantHelper::getSelectedTenantId() === $tenantId;

        NoerdUserSetting::query()
            ->where('user_id', $user->getKey())
            ->where('selected_tenant_id', $tenantId)
            ->update(['selected_tenant_id' => $user->firstTenantIdExcept($tenantId)]);

        $user->unsetRelation('userSetting');
        TenantHelper::clearCache();

        if ($selectedHere) {
            TenantHelper::clear();
        }
    }

    private function forgetMemberships(NoerdUser $user): void
    {
        $this->unsetRelation('users');
        $user->unsetRelation('tenants');
        $user->unsetRelation('adminTenants');
    }
}
