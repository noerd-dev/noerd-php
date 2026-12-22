<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Noerd\Enums\Profile;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\Locales;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\Tenancy;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Notifications\AddedToTenantNotification;
use Noerd\Notifications\EmailAddressChangedNotification;
use Noerd\Rules\AtLeastOneTrue;
use Noerd\Rules\FreeAsUsername;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The accounts and memberships an administrator manages; the account itself belongs to the person.
 *
 * @internal
 */
class NoerdUserAccountService
{
    private ?string $initialPassword = null;

    /**
     * What a person reads where their own sign-in names are locked.
     */
    public static function ownIdentityNotice(): string
    {
        if (! NoerdAuth::passwordLoginEnabled()) {
            return 'Only another super admin can change your e-mail address and your username.';
        }

        return NoerdAuth::usernameLoginEnabled()
            ? 'You change your own e-mail address in your profile. Only another super admin can change your username.'
            : 'You change your own e-mail address in your profile.';
    }

    /**
     * Create an account, or add the existing one with that address or username to the tenants; a membership it holds stays as it is.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(NoerdUser $admin, int $selectedTenantId, array $data): NoerdUser
    {
        $data = $this->normalized($data);
        $this->initialPassword = null;

        $existing = NoerdAuth::usernameLoginEnabled()
            ? NoerdUser::findForLogin((string) ($data['username'] ?? ''))
            : NoerdUser::findByEmail((string) ($data['email'] ?? ''));

        // A super admin is never capturable this way.
        if ($existing?->isSuperAdmin()) {
            throw new HttpException(403);
        }

        $target = $existing ?? new NoerdUser();
        $memberships = $this->assignableMemberships($admin, $target, $selectedTenantId, $data['memberships'] ?? [], creating: true);

        $rules = [...$this->identityRules($existing), ...$this->membershipRules($memberships)];
        $rules['access'] = ['array', 'min:1', new AtLeastOneTrue()];

        if ($existing === null) {
            $rules['name'] = ['required', 'string', 'max:255'];
            $rules['locale'] = ['required', Rule::in(array_keys(NoerdSettings::userLanguageOptions()))];
            $rules['format_locale'] = ['required', Rule::in(Locales::SUPPORTED)];
        }

        $validator = Validator::make(
            [...$data, 'memberships' => $memberships, 'access' => array_column($memberships, 'has_access')],
            $rules,
            attributes: [...self::attributeNames(), 'access' => __('Tenant Access')],
        );

        // The rule on all tenants together marks the field of the tenants, so ticking one clears it.
        if ($validator->fails()) {
            $errors = $validator->errors()->toArray();
            $errors['memberships'] = [...($errors['memberships'] ?? []), ...($errors['access'] ?? [])];
            unset($errors['access']);

            throw ValidationException::withMessages(array_filter($errors));
        }

        if ($existing !== null) {
            $this->assertNoMemberYet($existing, $memberships);
            $this->applyMemberships($admin, $existing, $selectedTenantId, $memberships, removeUnchecked: false, notify: true);

            return $existing;
        }

        $email = mb_trim((string) ($data['email'] ?? ''));

        // Without an address there is no reset link, so the administrator hands the password over.
        $password = $email === '' ? Str::password(12, symbols: false) : Str::random(32);

        $user = NoerdUser::create([
            'name' => $data['name'],
            'email' => $email === '' ? null : $email,
            'username' => $data['username'] ?? null,
            'password' => Hash::make($password),
        ]);

        $this->initialPassword = $email === '' ? $password : null;

        $this->applyMemberships($admin, $user, $selectedTenantId, $memberships, removeUnchecked: false, notify: false);

        $user->locale = (string) $data['locale'];
        $user->format_locale = Locales::isSupported((string) $data['format_locale']) ? (string) $data['format_locale'] : FormatHelper::tenantLocale();
        $user->save();

        if (($data['send_password_reset_mail'] ?? true) && $user->email !== null) {
            NoerdAuth::broker()->sendResetLink(['email' => $user->email]);
        }

        return $user;
    }

    /**
     * Change the memberships, and the account itself when the administrator may manage it.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(NoerdUser $admin, NoerdUser $user, int $selectedTenantId, array $data): NoerdUser
    {
        $data = $this->normalized($data);
        $memberships = $this->assignableMemberships($admin, $user, $selectedTenantId, $data['memberships'] ?? []);
        $manages = $this->canManageAccount($admin, $user);
        $own = $user->is($admin);

        $rules = $this->membershipRules($memberships);

        if ($manages) {
            $rules = [...$rules, ...($own ? [] : $this->identityRules($user))];
            $rules['name'] = ['sometimes', 'required', 'string', 'max:255'];
        }

        if ($own) {
            $this->assertOwnIdentityUnchanged($user, $data);
        }

        Validator::make([...$data, 'memberships' => $memberships], $rules, attributes: self::attributeNames())->validate();

        $this->assertEveryTenantAdministered($admin, $user, $selectedTenantId, $memberships);

        if ($manages) {
            $user->fill(array_intersect_key($data, array_flip(match (true) {
                $own => ['name'],
                NoerdAuth::usernameLoginEnabled() => ['name', 'email', 'username'],
                default => ['name', 'email'],
            })));
            $this->saveAccount($user);
        }

        $this->applyMemberships($admin, $user, $selectedTenantId, $memberships, removeUnchecked: true, notify: true);

        return $user;
    }

    /**
     * Save the account; a changed address is unverified unless its owner confirmed it, and the previous one is told.
     */
    public function saveAccount(NoerdUser $user, bool $addressVerified = false): void
    {
        $previousAddress = (string) $user->getOriginal('email');
        $addressChanged = $user->isDirty('email');

        if ($addressChanged) {
            $user->forceFill(['email_verified_at' => $addressVerified ? now() : null]);
        }

        $user->save();

        if ($addressChanged && $previousAddress !== '') {
            $address = (string) $user->email;

            $locale = $user->preferredLocale();

            DB::afterCommit(fn() => Notification::route('mail', $previousAddress)->notify((new EmailAddressChangedNotification($address))->locale($locale)));
        }
    }

    /**
     * The password of the account last created without an e-mail address, read once.
     */
    public function pullInitialPassword(): ?string
    {
        $password = $this->initialPassword;
        $this->initialPassword = null;

        return $password;
    }

    /**
     * Whether the administrator may change the account itself; never while impersonating.
     */
    public function canManageAccount(NoerdUser $admin, NoerdUser $user): bool
    {
        if (AccessHelper::isSuperAdmin($admin)) {
            return true;
        }

        return $user->exists && $user->is($admin) && ! ImpersonationService::active();
    }

    /**
     * The tenants whose membership the administrator may set.
     *
     * @return Collection<int, NoerdTenant>
     */
    public function assignableTenants(NoerdUser $admin, NoerdUser $user, ?int $selectedTenantId): Collection
    {
        $tenants = $admin->adminTenants()->get();

        if (AccessHelper::isSuperAdmin($admin)) {
            $ids = array_filter([$selectedTenantId]);

            if ($user->exists) {
                $ids = array_merge($ids, $user->tenants()->pluck('noerd_tenants.id')->all());
            }

            $tenants = $tenants->merge(NoerdTenant::query()->whereKey($ids)->get());
        }

        return $tenants->unique('id')->sortBy('name')->values()->toBase();
    }

    /**
     * The labels of the form, so a message names the field the person sees.
     *
     * @return array<string, string>
     */
    private static function attributeNames(): array
    {
        return [
            'name' => __('Name'),
            'username' => __('Username'),
            'email' => __('Email'),
            'locale' => __('Language'),
            'format_locale' => __('Locale'),
        ];
    }

    /**
     * The profile proves that a new address belongs to the person, so it is the only way.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertOwnIdentityUnchanged(NoerdUser $user, array $data): void
    {
        foreach (['email', 'username'] as $field) {
            if (array_key_exists($field, $data) && mb_strtolower((string) $data[$field]) !== mb_strtolower((string) $user->{$field})) {
                throw ValidationException::withMessages([$field => __(self::ownIdentityNotice())]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalized(array $data): array
    {
        if (! NoerdAuth::usernameLoginEnabled()) {
            unset($data['username']);
        } elseif (is_string($data['username'] ?? null)) {
            $data['username'] = mb_strtolower(mb_trim($data['username']));
            $data['username'] = $data['username'] === '' ? null : $data['username'];
        }

        if (is_string($data['email'] ?? null)) {
            $data['email'] = mb_strtolower(mb_trim($data['email']));
        }

        return $data;
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function identityRules(?NoerdUser $user = null): array
    {
        $rules = NoerdAuth::usernameLoginEnabled()
            ? [
                'email' => ['nullable', 'string', 'email', 'max:255'],
                'username' => ['required', 'string', 'max:' . NoerdUser::USERNAME_MAX_LENGTH, 'regex:' . NoerdUser::USERNAME_PATTERN],
            ]
            : ['email' => ['required', 'string', 'email', 'max:255']];

        $rules['email'][] = Rule::unique('noerd_users', 'email')->ignore($user?->getKey());

        if (isset($rules['username'])) {
            $rules['username'][] = Rule::unique('noerd_users', 'username')->ignore($user?->getKey());
        } else {
            $rules['email'][] = new FreeAsUsername($user);
        }

        return $rules;
    }

    /**
     * @param  array<int, array{has_access: bool, profile: string}>  $memberships
     * @return array<string, list<mixed>>
     */
    private function membershipRules(array $memberships): array
    {
        $rules = [];
        $profileKeys = array_keys(app(ProfileRegistryService::class)->options());

        foreach ($memberships as $tenantId => $membership) {
            if ($membership['has_access']) {
                $rules["memberships.{$tenantId}.profile"] = ['required', Rule::in($profileKeys)];
            }
        }

        return $rules;
    }

    /**
     * Adding a person never changes the profile of a member.
     *
     * @param  array<int, array{has_access: bool, profile: string}>  $memberships
     *
     * @throws ValidationException
     */
    private function assertNoMemberYet(NoerdUser $user, array $memberships): void
    {
        $chosen = array_keys(array_filter($memberships, fn(array $membership): bool => $membership['has_access']));
        $joined = $user->tenants()->whereKey($chosen)->orderBy('name')->pluck('name');

        if ($joined->isEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            NoerdAuth::usernameLoginEnabled() ? 'username' : 'email' => Tenancy::multiple()
                ? __('This person is a member of :tenants already. Change the profile in their account.', ['tenants' => $joined->implode(', ')])
                : __('This person has access already. Change the profile in their account.'),
        ]);
    }

    /**
     * Reduce the requested memberships to the tenants this administrator may assign.
     *
     * @return array<int, array{has_access: bool, profile: string}>
     */
    private function assignableMemberships(NoerdUser $admin, NoerdUser $user, int $selectedTenantId, mixed $requested, bool $creating = false): array
    {
        $requested = is_array($requested) ? $requested : [];
        $joins = $creating && ! Tenancy::multiple();
        $joined = $user->exists ? $user->tenants()->pluck('noerd_tenants.id')->all() : [];
        $memberships = [];

        foreach ($this->assignableTenants($admin, $user, $selectedTenantId) as $tenant) {
            $value = $requested[$tenant->id] ?? null;

            if (! is_array($value)) {
                if (! $joins) {
                    continue;
                }

                $value = [];
            }

            $memberships[(int) $tenant->id] = [
                'has_access' => (bool) ($value['has_access'] ?? ($joins || in_array($tenant->id, $joined, true))),
                'profile' => (string) ($value['profile'] ?? Profile::User->value),
            ];
        }

        return $memberships;
    }

    /**
     * @param  array<int, array{has_access: bool, profile: string}>  $memberships
     */
    private function assertEveryTenantAdministered(NoerdUser $admin, NoerdUser $user, int $selectedTenantId, array $memberships): void
    {
        $messages = [];
        $tenants = $this->assignableTenants($admin, $user, $selectedTenantId)->keyBy('id');

        foreach ($memberships as $tenantId => $membership) {
            $tenant = $tenants->get($tenantId);

            if (! $tenant instanceof NoerdTenant || (! $membership['has_access'] && $user->is($admin))) {
                continue;
            }

            if ($tenant->wouldLoseLastAdmin($user, $membership['has_access'] ? $membership['profile'] : null)) {
                $messages["memberships.{$tenantId}.profile"] = __('This is the only administrator of :tenant. Assign another administrator first.', ['tenant' => $tenant->name]);
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * Mail a person added to a tenant of an existing account.
     *
     * @param  array<int, array{has_access: bool, profile: string}>  $memberships
     */
    private function applyMemberships(NoerdUser $admin, NoerdUser $user, int $selectedTenantId, array $memberships, bool $removeUnchecked, bool $notify): void
    {
        $tenants = $this->assignableTenants($admin, $user, $selectedTenantId)->keyBy('id');

        foreach ($memberships as $tenantId => $membership) {
            $tenant = $tenants->get($tenantId);

            if (! $tenant instanceof NoerdTenant) {
                continue;
            }

            if ($membership['has_access']) {
                if ($tenant->addMember($user, $membership['profile'])) {
                    if ($notify && ! $user->is($admin)) {
                        $user->notify(new AddedToTenantNotification($tenant->name, (string) ($admin->name ?: $admin->loginName())));
                    }
                } else {
                    $tenant->setMemberProfile($user, $membership['profile']);
                }
            } elseif ($removeUnchecked && ! $user->is($admin)) {
                $tenant->removeMember($user);
            }
        }
    }
}
