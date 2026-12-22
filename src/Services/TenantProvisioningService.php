<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Noerd\Data\ProvisioningResult;
use Noerd\Enums\Profile;
use Noerd\Helpers\Tenancy;
use Noerd\Helpers\TenantSelection;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;

/**
 * Create and delete tenants; checks no permission, the caller does.
 */
final class TenantProvisioningService
{
    public const FIRST_TENANT = 'Default';

    public function __construct(
        private readonly TenantAppAssignmentsService $tenantAppAssignmentsService,
        private readonly TenantDeletionService $tenantDeletionService,
    ) {}

    /**
     * Validate the name and that a further tenant is allowed.
     *
     * @throws ValidationException
     */
    public static function validate(string $name): void
    {
        Validator::make(['name' => $name], ['name' => ['required', 'string', 'min:3', 'max:50']])->validate();

        if (! Tenancy::enabled() && NoerdTenant::query()->exists()) {
            throw ValidationException::withMessages([
                'name' => __('No further tenant can be created in this installation.'),
            ]);
        }
    }

    /**
     * @param  list<string>  $apps
     *
     * @throws ValidationException when the name is not valid or no further tenant is allowed
     */
    public function create(string $name, ?NoerdUser $admin = null, array $apps = [], ?NoerdTenant $copyAppsFrom = null): NoerdTenant
    {
        $name = mb_trim($name);
        self::validate($name);

        return DB::transaction(function () use ($name, $admin, $apps, $copyAppsFrom): NoerdTenant {
            $tenant = new NoerdTenant();
            $tenant->name = $name;
            $tenant->save();

            if ($admin instanceof NoerdUser) {
                $tenant->addMember($admin, Profile::Admin->value);
            }

            foreach ($copyAppsFrom?->tenantApps()->get() ?? [] as $app) {
                $tenant->assignApp($app, [
                    'is_hidden' => (bool) $app->pivot->getAttribute('is_hidden'),
                    'sort_order' => (int) $app->pivot->getAttribute('sort_order'),
                ]);
            }

            if ($apps !== []) {
                $this->tenantAppAssignmentsService->assign($apps, [(int) $tenant->id]);
            }

            return $tenant;
        });
    }

    /**
     * Create the first tenant with every active app when there is none; null when one exists.
     */
    public function createFirst(): ?NoerdTenant
    {
        if (NoerdTenant::query()->exists()) {
            return null;
        }

        return $this->create(self::FIRST_TENANT, apps: NoerdApp::query()->where('is_active', true)->orderBy('id')->pluck('name')->all());
    }

    /**
     * Create the tenant when missing, else add the administrator and apps on top; run again by migrations.
     *
     * @param  list<string>  $apps
     *
     * @throws ValidationException
     */
    public function ensure(string $name, ?string $admin = null, array $apps = []): ProvisioningResult
    {
        $result = new ProvisioningResult();
        $name = mb_trim($name);
        $existing = NoerdTenant::query()->where('name', $name)->first();
        $user = null;

        if ($admin !== null && $admin !== '') {
            $user = NoerdUser::findForLogin($admin);

            if (! $user instanceof NoerdUser) {
                $result->notice("No account signs in as \"{$admin}\" on this system — {$name} gets no administrator.");
            }
        }

        if (! $existing instanceof NoerdTenant) {
            $existing = $this->create($name, $user);
            $result->changed("Tenant {$existing->name} created (id {$existing->id}).");
        } elseif ($user instanceof NoerdUser && $existing->addMember($user, Profile::Admin->value)) {
            $result->changed("{$user->loginName()} administers {$existing->name}.");
        }

        if ($apps !== []) {
            $result->merge($this->tenantAppAssignmentsService->assign($apps, [(int) $existing->id]));
        }

        return $result;
    }

    /**
     * Delete a tenant by id or name; an unknown tenant is a notice.
     */
    public function delete(int|string $tenant): ProvisioningResult
    {
        $result = new ProvisioningResult();
        $found = TenantSelection::one($tenant, $result);

        if ($found instanceof NoerdTenant) {
            $this->tenantDeletionService->delete($found);
            $result->changed("Tenant {$found->name} deleted.");
        }

        return $result;
    }
}
