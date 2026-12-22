<?php

declare(strict_types=1);

namespace Noerd\Resources\Core;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Noerd\Enums\Profile;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\Tenancy;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdLogin;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Resource;
use Noerd\Services\NoerdUserAccountService;
use Noerd\Services\NoerdUserAdministrationService;
use Noerd\Services\ProfileRegistryService;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The accounts an administrator manages in Setup → Users.
 */
class NoerdUserResource extends Resource
{
    /** The tenant filter value of the accounts without any tenant. */
    public const WITHOUT_TENANT = 'none';

    public const TENANT_OPTIONS = 'noerdUserTenants';

    private const WRITE_ONLY = ['locale', 'format_locale', 'send_password_reset_mail'];

    private const ACCOUNT_FIELDS = ['name', 'email', 'username'];

    private const SIGN_IN_FIELDS = ['email', 'username'];

    private const NEW_ACCOUNT_FIELDS = ['locale', 'format_locale', 'send_password_reset_mail'];

    public static function model(): string
    {
        return NoerdUser::class;
    }

    public static function contract(): array
    {
        return [
            'label' => 'user',
            'operations' => ['list', 'get', 'create', 'update', 'delete'],
            'tenantColumn' => null,
            'fields' => [
                'name' => ['type' => 'string', 'nullable' => true, 'sortable' => true, 'max' => 255],
                'email' => ['type' => 'string', 'nullable' => true, 'sortable' => true, 'max' => 255],
                'username' => ['type' => 'string', 'nullable' => true, 'sortable' => true, 'max' => NoerdUser::USERNAME_MAX_LENGTH],
                'locale' => ['type' => 'string', 'nullable' => true, 'createOnly' => true],
                'format_locale' => ['type' => 'string', 'nullable' => true, 'createOnly' => true],
                'send_password_reset_mail' => ['type' => 'boolean', 'nullable' => true, 'createOnly' => true],
                'memberships' => ['type' => 'map', 'nullable' => true, 'description' => 'Tenant id => {has_access, profile}: the memberships the administrator sets.'],
                'profile_for_tenant' => ['type' => 'mixed', 'readOnly' => true, 'description' => 'The profile of the account in the tenant the administrator works in: {badge, text}.'],
                'last_login_at' => ['type' => 'datetime', 'nullable' => true, 'readOnly' => true, 'sortable' => true, 'description' => 'When the person last signed in.'],
            ],
            'filters' => [
                'tenant_id' => ['type' => 'string', 'nullable' => true],
            ],
        ];
    }

    public static function ownsModel(): bool
    {
        return false;
    }

    /**
     * "Without tenant" lists the accounts that lost their last membership.
     *
     * @return array<int|string, string>
     */
    public static function tenantOptions(): array
    {
        $user = NoerdAuth::user();

        if (! Tenancy::multiple()) {
            return AccessHelper::isSuperAdmin()
                ? NoerdTenant::query()->pluck('id')->mapWithKeys(fn(mixed $id): array => [$id => __('With access')])->all()
                    + [self::WITHOUT_TENANT => __('Without access')]
                : [];
        }

        $options = AccessHelper::isSuperAdmin()
            ? NoerdTenant::query()->orderBy('id')->pluck('name', 'id')->all()
            : ($user?->administeredTenants() ?? collect())->pluck('name', 'id')->all();

        if (AccessHelper::isSuperAdmin()) {
            $options[self::WITHOUT_TENANT] = __('Without tenant');
        }

        return $options;
    }

    public function eagerLoads(): array
    {
        return [
            'tenants',
            'latestLogin',
        ];
    }



    /**
     * A tenant admin never sees a super admin account.
     *
     * @return Builder<NoerdUser>
     */
    public function newQuery(): Builder
    {
        $query = NoerdUser::query();
        $user = NoerdAuth::user();

        if (! $user instanceof NoerdUser) {
            return $query->whereRaw('1 = 0');
        }

        if (! AccessHelper::isSuperAdmin($user)) {
            $administered = $user->adminTenants()->pluck('noerd_tenants.id');

            $query->where('super_admin', false)
                ->whereHas('tenants', fn(Builder $tenants) => $tenants->whereIn('noerd_tenants.id', $administered));
        }

        return $query;
    }

    public function applyFilters(Builder $query, array $filters): void
    {
        $tenant = $filters['tenant_id'] ?? null;
        unset($filters['tenant_id']);

        if ($tenant === self::WITHOUT_TENANT) {
            AccessHelper::isSuperAdmin()
                ? $query->whereDoesntHave('tenants')
                : $query->whereRaw('1 = 0');
        } elseif ((int) $tenant > 0) {
            $query->whereHas('tenants', fn(Builder $tenants) => $tenants->whereKey((int) $tenant));
        }

        parent::applyFilters($query, $filters);
    }

    public function values(Model $record): array
    {
        return array_diff_key(parent::values($record), array_flip(self::WRITE_ONLY));
    }

    /**
     * @param  NoerdUser  $record
     */
    public function currentValue(Model $record, string $field): mixed
    {
        if ($field === 'last_login_at') {
            return $record->latestLogin?->created_at;
        }

        if ($field === 'memberships') {
            return $this->memberships($record);
        }

        return in_array($field, self::WRITE_ONLY, true) ? null : parent::currentValue($record, $field);
    }

    /**
     * Accounts that never signed in come first ascending, last descending.
     */
    public function order(Builder $query, ?string $sort = null, string $direction = 'asc'): void
    {
        if ($sort !== 'last_login_at') {
            parent::order($query, $sort, $direction);

            return;
        }

        $latestLogin = NoerdLogin::query()
            ->withoutImpersonations()
            ->select('created_at')
            ->whereColumn('user_id', $query->getModel()->getQualifiedKeyName())
            ->latest()
            ->limit(1);

        $query->orderBy($latestLogin, $direction === 'desc' ? 'desc' : 'asc')
            ->orderBy($query->getModel()->getQualifiedKeyName());
    }

    public function performCreate(array $data): Model
    {
        $noerdUserAccountService = app(NoerdUserAccountService::class);
        $user = $noerdUserAccountService->create($this->user(), TenantHelper::requireTenantId(), $data);

        if (($password = $noerdUserAccountService->pullInitialPassword()) !== null) {
            $this->answer(__('This account has no e-mail address, so no link could be sent. Hand this password to the person — it is shown only once:'), $user, [
                ['label' => __('Password'), 'value' => $password, 'secret' => true],
            ]);
        }

        return $user;
    }

    public function performUpdate(Model $record, array $data): Model
    {
        return app(NoerdUserAccountService::class)->update($this->user(), $record, (int) TenantHelper::currentTenantId(), $data);
    }

    /**
     * "Delete" is "Remove from tenant": the membership ends, the account stays.
     *
     * @param  NoerdUser  $record
     */
    public function performDelete(Model $record): void
    {
        $tenant = NoerdTenant::findOrFail(TenantHelper::requireTenantId());

        if (! $this->user()->isAdmin($tenant->id) && ! $this->user()->isSuperAdmin()) {
            throw new HttpException(403);
        }

        app(NoerdUserAdministrationService::class)->removeFromTenant($record, $tenant);
        $this->answer(Tenancy::multiple() ? __('Removed from tenant') : __('Access removed'), $record);
    }

    /**
     * @param  NoerdUser  $record
     */
    public function deletionBlocker(Model $record): ?string
    {
        $tenant = NoerdTenant::find(TenantHelper::currentTenantId());

        return match (true) {
            $record->getKey() === NoerdAuth::id() => __('You cannot remove your own access.'),
            $tenant === null || ! app(NoerdUserAdministrationService::class)->belongsToSelectedTenant((string) $record->getKey()) => __('This account has no access to the selected tenant.'),
            $tenant->wouldLoseLastAdmin($record) => __('This is the only administrator of :tenant. Assign another administrator first.', ['tenant' => $tenant->name]),
            default => null,
        };
    }

    public function defaults(array $given = []): array
    {
        return [
            'locale' => NoerdSettings::defaultUserLanguage(),
            'format_locale' => FormatHelper::tenantLocale(),
            'send_password_reset_mail' => true,
            'memberships' => $this->memberships(new NoerdUser()),
        ];
    }

    /**
     * What the YAML cannot ask: the username switch, whose account this is, and the tenants to set.
     */
    public function detailLayout(array $layout, array $query, ?string $modelId): array
    {
        $user = $this->editedUser($modelId);
        $readOnly = match ($this->identityOf($user)) {
            'locked' => self::ACCOUNT_FIELDS,
            'own' => self::SIGN_IN_FIELDS,
            default => [],
        };
        $drop = [...(NoerdAuth::usernameLoginEnabled() ? [] : ['username']), ...($user === null ? [] : self::NEW_ACCOUNT_FIELDS)];
        $fields = array_values(array_filter($layout['fields'] ?? [], fn(array $field): bool => ! in_array($field['field'] ?? null, $drop, true)));

        // The name a person signs in with is never empty.
        $signInName = NoerdAuth::usernameLoginEnabled() ? 'username' : 'email';

        $layout['fields'] = LayoutFields::map($fields, fn(array $field): array => match (true) {
            in_array($field['field'] ?? null, $readOnly, true) => [...$field, 'readOnly' => true],
            ($field['field'] ?? null) === $signInName => [...$field, 'required' => true],
            default => $field,
        });

        return $layout;
    }

    public function screenLayout(array $layout, array $query, ?string $modelId): array
    {
        $admin = $this->user();
        $user = $this->editedUser($modelId);
        $identity = $this->identityOf($user);
        $noerdUserAccountService = app(NoerdUserAccountService::class);
        $noerdUserAdministrationService = app(NoerdUserAdministrationService::class);

        $layout['fields'] = LayoutFields::map($layout['fields'] ?? [], fn(array $field): array => ($field['type'] ?? null) !== 'tenantAccess' ? $field : [
            ...$field,
            ...(Tenancy::multiple() ? [] : ['label' => 'Profile', 'single' => true]),
            'tenants' => $noerdUserAccountService->assignableTenants($admin, $user ?? new NoerdUser(), TenantHelper::currentTenantId())
                ->map(fn(NoerdTenant $tenant): array => ['id' => (int) $tenant->id, 'name' => (string) $tenant->name])
                ->values()
                ->all(),
            'profileOptions' => [
                ...($this->hasNoAccess($user) ? [['value' => '', 'label' => __('No access')]] : []),
                ...collect(app(ProfileRegistryService::class)->options())
                    ->map(fn(mixed $label, mixed $key): array => ['value' => (string) $key, 'label' => (string) $label])
                    ->values()
                    ->all(),
            ],
        ]);

        if ($identity !== null) {
            array_unshift($layout['fields'], [
                'type' => 'notice',
                'span' => 12,
                'label' => $identity === 'own'
                    ? NoerdUserAccountService::ownIdentityNotice()
                    : 'Name, e-mail and username belong to the person — they change them in their profile.',
            ]);
        }

        // The password and the deletion belong to the account, not to a tenant.
        $layout['tabs'] = count($layout['tabs'] ?? []) < 2 ? [] : $layout['tabs'];
        $layout['actions'] = array_values(array_filter($layout['actions'] ?? [], fn(array $action): bool => match ($action['route'] ?? null) {
            'noerd.users.password' => $user !== null && $noerdUserAdministrationService->canSetPassword($admin, $user),
            'noerd.users.account.delete' => $user !== null && $noerdUserAdministrationService->canDeleteAccount($admin, $user),
            default => true,
        }));

        return [
            ...$layout,
            'deleteLabel' => Tenancy::multiple() ? 'Remove from tenant' : 'Remove access',
            'deleteMessage' => Tenancy::multiple() ? 'Remove this user from the tenant?' : "Remove this user's access?",
        ];
    }

    /**
     * A list may name `latestLogin.created_at` as well as `last_login_at`.
     */
    protected function relatedColumns(): array
    {
        return ['latestLogin' => ['created_at']];
    }

    /**
     * The memberships the administrator may set, by tenant; read from loaded relations, a list asks per row.
     *
     * @return array<int, array{has_access: bool, profile: string}>
     */
    private function memberships(NoerdUser $record): array
    {
        $admin = $this->user();
        $profiles = $record->exists ? $record->tenants->mapWithKeys(fn(NoerdTenant $tenant): array => [$tenant->id => $tenant->pivot->getAttribute('profile_key')])->all() : [];
        $ids = $admin->tenants->filter(fn(NoerdTenant $tenant): bool => $tenant->pivot->getAttribute('profile_key') === Profile::Admin->value)->modelKeys();

        if (AccessHelper::isSuperAdmin($admin)) {
            $ids = [...$ids, ...array_filter([TenantHelper::currentTenantId()]), ...array_keys($profiles)];
        }

        $memberships = [];

        $without = $this->hasNoAccess($record) ? '' : Profile::User->value;

        foreach (array_unique($ids) as $id) {
            $memberships[$id] = [
                'has_access' => array_key_exists($id, $profiles) || (! $record->exists && ! Tenancy::multiple()),
                'profile' => (string) ($profiles[$id] ?? $without),
            ];
        }

        return $memberships;
    }

    /**
     * With one tenant the profile alone shows the access, so an account without it says so.
     */
    private function hasNoAccess(?NoerdUser $record): bool
    {
        return $record !== null && $record->exists && ! Tenancy::multiple() && $record->tenants->isEmpty();
    }

    private function user(): NoerdUser
    {
        $user = NoerdAuth::user();

        if (! $user instanceof NoerdUser) {
            throw new HttpException(403);
        }

        return $user;
    }

    private function editedUser(?string $modelId): ?NoerdUser
    {
        $user = $modelId === null ? null : $this->newQuery()->find($modelId);

        return $user instanceof NoerdUser ? $user : null;
    }

    /**
     * Whose sign-in names the form shows: the person's own, those of an account locked for them, or neither.
     *
     * @return 'own'|'locked'|null
     */
    private function identityOf(?NoerdUser $user): ?string
    {
        $admin = $this->user();

        return match (true) {
            $user === null => null,
            ! app(NoerdUserAccountService::class)->canManageAccount($admin, $user) => 'locked',
            $user->is($admin) => 'own',
            default => null,
        };
    }
}
