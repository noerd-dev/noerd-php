<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Noerd\Database\Factories\NoerdUserFactory;
use Noerd\Enums\Profile;
use Noerd\Helpers\Locales;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Notifications\NoerdResetPassword;
use Noerd\Services\ImpersonationService;
use Noerd\Services\ProfileRegistryService;
use Noerd\Services\RequestStateService;
use Noerd\Services\SignInBlockerRegistryService;

class NoerdUser extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<NoerdUserFactory> */
    use HasFactory;
    use Notifiable;

    /**
     * A username chosen by hand: lowercase, no spaces, may look like an e-mail address.
     */
    public const USERNAME_PATTERN = '/^[a-z0-9][a-z0-9._@+-]*$/';

    public const USERNAME_MAX_LENGTH = 255;


    protected $guarded = ['id', 'super_admin'];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @var array{0: int|null}|null Selection assigned before the first save.
     */
    private ?array $pendingSelectedTenantId = null;

    /**
     * Find the account by its sign-in name, case-insensitive.
     *
     * While usernames are off the username is the e-mail address, so switching the mode signs nobody out.
     */
    public static function findForLogin(string $login): ?self
    {
        $login = mb_strtolower(mb_trim($login));

        if ($login === '') {
            return null;
        }

        return self::tableHasUsername()
            ? static::query()->where('username', $login)->first()
            : static::findByEmail($login);
    }

    /**
     * Find the account by e-mail address, case-insensitive; never use it for a sign-in.
     */
    public static function findByEmail(string $email): ?self
    {
        $email = mb_strtolower(mb_trim($email));

        return $email === ''
            ? null
            : static::query()->where('email', $email)->first();
    }

    /**
     * Send noerd's own reset link, since noerd does not claim `password.reset`.
     *
     * @param  string  $token  (untyped to stay compatible with the framework signature)
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new NoerdResetPassword($token));
    }

    /**
     * Why the account may never sign in itself, or null when it may.
     */
    public function signInRefusal(): ?string
    {
        return app(SignInBlockerRegistryService::class)->refusal($this);
    }

    /**
     * The name the person signs in with.
     */
    public function loginName(): string
    {
        return (string) ($this->username ?? $this->email);
    }

    /**
     * While impersonated, the memberships shrink to the tenant the impersonation is bound to.
     *
     * @return BelongsToMany<NoerdTenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->pinnedToImpersonatedTenant(
            $this->belongsToMany(NoerdTenant::class, 'noerd_tenant_user', 'user_id', 'tenant_id')
                ->withPivot('profile_key'),
        );
    }

    /**
     * @return HasOne<NoerdLogin, $this>
     */
    public function latestLogin(): HasOne
    {
        return $this->hasOne(NoerdLogin::class, 'user_id')->ofMany(['id' => 'max'], fn(Builder $query) => $query->scopes('withoutImpersonations'));
    }

    /**
     * @return BelongsToMany<NoerdTenant, $this>
     */
    public function adminTenants(): BelongsToMany
    {
        return $this->pinnedToImpersonatedTenant(
            $this->belongsToMany(NoerdTenant::class, 'noerd_tenant_user', 'user_id', 'tenant_id')
                ->withPivot('profile_key')
                ->wherePivot('profile_key', Profile::Admin->value),
        );
    }

    public function initials(): string
    {
        if ($this->name) {
            $name = explode(' ', $this->name);
            $initials = mb_substr($name[0], 0, 1);
            if (isset($name[1])) {
                $initials .= mb_substr($name[1], 0, 1);
            } else {
                $initials .= mb_substr($name[0], 1, 1);
            }

            return mb_strtoupper($initials);
        }

        return mb_strtoupper(mb_substr($this->loginName(), 0, 2));
    }

    /**
     * The tenants the user may work in: the memberships, a super admin included.
     *
     * Always read fresh, so a membership revoked mid-request is seen.
     *
     * @return Collection<int, NoerdTenant>
     */
    public function accessibleTenants(): Collection
    {
        return $this->tenants()->orderBy('noerd_tenants.id')->get();
    }

    /**
     * The tenant selected once the given one is gone.
     */
    public function firstTenantIdExcept(int $tenantId): ?int
    {
        $id = NoerdTenant::query()->whereKeyNot($tenantId)->orderBy('id')
            ->whereRelation('users', 'noerd_users.id', $this->getKey())->value('id');

        return $id === null ? null : (int) $id;
    }

    public function canAccessTenant(int $tenantId): bool
    {
        if (RequestStateService::checksManyPeople()) {
            $members = RequestStateService::remember("members.{$tenantId}", fn(): array => array_flip(
                DB::table('noerd_tenant_user')->where('tenant_id', $tenantId)->pluck('user_id')->map(intval(...))->all(),
            ));

            return isset($members[(int) $this->getKey()]);
        }

        return RequestStateService::remember("member.{$this->getKey()}.{$tenantId}", fn(): bool => $this->tenants()->whereKey($tenantId)->exists());
    }

    /**
     * The tenants with an ADMIN membership.
     *
     * @return Collection<int, NoerdTenant>
     */
    public function administeredTenants(): Collection
    {
        return $this->adminTenants()->orderBy('noerd_tenants.id')->get();
    }

    /**
     * The raw profile key in the given tenant, or in the tenant of the current request.
     */
    public function currentProfileKey(?int $tenantId = null): ?string
    {
        $tenantId ??= TenantHelper::currentTenantId() ?? $this->selected_tenant_id;

        if (! $tenantId) {
            return null;
        }

        $key = $this->tenants->firstWhere('id', $tenantId)?->pivot?->getAttribute('profile_key');

        return $key === null ? null : (string) $key;
    }

    /**
     * The built-in profile; a module-registered profile key resolves to null.
     */
    public function currentProfile(?int $tenantId = null): ?Profile
    {
        $key = $this->currentProfileKey($tenantId);

        return $key === null ? null : Profile::tryFrom($key);
    }

    /**
     * Whether the user administers the given tenant, or the tenant of the current request.
     *
     * The ADMIN profile is per tenant; without a resolved tenant this fails closed.
     */
    public function isAdmin(?int $tenantId = null): bool
    {
        return $this->currentProfile($tenantId) === Profile::Admin;
    }

    /**
     * Whether the user administers any tenant. Never use it for authorization.
     */
    public function isAdminOfAnyTenant(): bool
    {
        // Read fresh, so an assignment made earlier in the request is seen.
        return $this->isSuperAdmin() || $this->adminTenants()->exists();
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->super_admin;
    }

    /**
     * @return HasOne<NoerdUserSetting, $this>
     */
    public function userSetting(): HasOne
    {
        return $this->hasOne(NoerdUserSetting::class, 'user_id', 'id');
    }

    public function preferredLocale(): string
    {
        return $this->locale;
    }

    /**
     * Keep the sign-in names in step: while usernames are off the username is the e-mail address.
     *
     * Only attributes the model carries are touched, so a partial select changes nothing.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            $attributes = $user->getAttributes();
            $hasEmail = array_key_exists('email', $attributes);
            $hasUsername = array_key_exists('username', $attributes);

            if ($hasEmail) {
                $email = mb_strtolower(mb_trim((string) $user->email));
                $user->email = $email === '' ? null : $email;
            }

            if ($hasUsername) {
                $username = mb_strtolower(mb_trim((string) $user->username));
                $user->username = $username === '' ? null : $username;
            }

            $mayWriteUsername = $hasUsername || (($hasEmail || ! $user->exists) && self::tableHasUsername());

            if ($hasEmail && $user->email !== null && $mayWriteUsername) {
                if (! NoerdAuth::usernameLoginEnabled() || ($hasUsername ? $user->username === null : ! $user->exists)) {
                    $user->username = $user->email;
                    $hasUsername = true;
                }
            }

            $emailMissing = $hasEmail ? $user->email === null : ! $user->exists;
            $usernameMissing = $hasUsername ? $user->username === null : ! $user->exists;

            if ($emailMissing && $usernameMissing) {
                throw new InvalidArgumentException('An account needs an e-mail address or a username.');
            }

            $chosenByHand = $user->username !== null
                && $user->isDirty('username')
                && $user->username !== mb_strtolower((string) $user->email);

            if ($user->username !== null && (
                mb_strlen($user->username) > self::USERNAME_MAX_LENGTH
                || ($chosenByHand && preg_match(self::USERNAME_PATTERN, $user->username) !== 1)
            )) {
                throw new InvalidArgumentException("The username [{$user->username}] is not valid.");
            }
        });

        static::saved(function (self $user): void {
            if ($user->pendingSelectedTenantId !== null) {
                [$value] = $user->pendingSelectedTenantId;
                $user->pendingSelectedTenantId = null;
                $user->selected_tenant_id = $value;
            }
        });
    }

    protected static function newFactory(): NoerdUserFactory
    {
        return NoerdUserFactory::new();
    }

    /**
     * @return Attribute<array{badge: string, text: string}, never>
     */
    protected function profileForTenant(): Attribute
    {
        return Attribute::make(get: function (): array {
            $key = $this->currentProfileKey();

            // An unregistered profile key shows as the raw key.
            $label = $key === null ? '' : (app(ProfileRegistryService::class)->get($key) ?? $key);

            if ($this->isSuperAdmin()) {
                return ['badge' => __('Super Admin'), 'text' => $label];
            }

            return ['badge' => $label, 'text' => ''];
        });
    }

    /**
     * The settings row, created on first access; readers use the userSetting() relation.
     *
     * @return Attribute<NoerdUserSetting, never>
     */
    protected function setting(): Attribute
    {
        return Attribute::make(get: function (): NoerdUserSetting {
            if (! $this->relationLoaded('userSetting') || $this->userSetting === null) {
                $setting = $this->userSetting()->firstOrCreate(
                    ['user_id' => $this->id],
                    ['locale' => 'en'],
                );
                $this->setRelation('userSetting', $setting);
            }

            return $this->userSetting;
        })->withoutObjectCaching();
    }

    /**
     * @return Attribute<int|null, int|null>
     */
    protected function selectedTenantId(): Attribute
    {
        return Attribute::make(
            get: function (): ?int {
                // Only the signed-in user reads the session; every other instance reads its stored setting.
                if ($this->isSignedInUser()) {
                    return TenantHelper::getSelectedTenantId();
                }

                if (! $this->relationLoaded('userSetting')) {
                    $this->setRelation('userSetting', $this->userSetting()->first());
                }

                return $this->userSetting?->selected_tenant_id;
            },
            // The value lives in the settings row and the session, never in a column.
            set: function (?int $value): array {
                // An unsaved user persists the selection on `saved`.
                if (! $this->exists) {
                    $this->pendingSelectedTenantId = [$value];

                    return [];
                }

                $this->setting->update(['selected_tenant_id' => $value]);

                if ($this->isSignedInUser()) {
                    TenantHelper::setSelectedTenantId($value);
                }

                return [];
            },
        );
    }

    /**
     * @return Attribute<string, string>
     */
    protected function locale(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                // Read-only: a missing settings row must not trigger the write path on every request.
                if (! $this->relationLoaded('userSetting')) {
                    $this->setRelation('userSetting', $this->userSetting()->first());
                }

                return $this->userSetting->locale ?? 'en';
            },
            set: function (string $value): array {
                $this->setting->update(['locale' => $value]);

                return [];
            },
        );
    }

    /**
     * The formatting locale (`en-US`); null means the tenant locale.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function formatLocale(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                if (! $this->relationLoaded('userSetting')) {
                    $this->setRelation('userSetting', $this->userSetting()->first());
                }

                $formatLocale = $this->userSetting?->format_locale;

                return Locales::isSupported($formatLocale) ? Locales::normalize($formatLocale) : null;
            },
            set: function (?string $value): array {
                $this->setting->update(['format_locale' => $value]);

                return [];
            },
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'super_admin' => 'boolean',
        ];
    }

    /**
     * Whether the table has a username column; a host subclass may not.
     */
    private static function tableHasUsername(): bool
    {
        static $known = [];

        $model = static::query()->getModel();
        $key = ($model->getConnectionName() ?? '') . '|' . $model->getTable();

        return $known[$key] ??= Schema::connection($model->getConnectionName())->hasColumn($model->getTable(), 'username');
    }

    /**
     * @param  BelongsToMany<NoerdTenant, $this>  $memberships
     * @return BelongsToMany<NoerdTenant, $this>
     */
    private function pinnedToImpersonatedTenant(BelongsToMany $memberships): BelongsToMany
    {
        if (ImpersonationService::isImpersonated($this)) {
            // Fails closed: an impersonation without a bound tenant reaches none.
            $memberships->where('noerd_tenants.id', ImpersonationService::pinnedTenantId() ?? 0);
        }

        return $memberships;
    }

    /**
     * Whether this is the user signed in on the noerd guard.
     */
    private function isSignedInUser(): bool
    {
        $authenticated = NoerdAuth::user();

        return $authenticated !== null && $this->is($authenticated);
    }
}
