<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Noerd\Enums\Profile;
use Noerd\Helpers\AccessHelper;
use Noerd\Http\Controllers\Setup\SetupController;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\NoerdUserAdministrationService;
use Noerd\Services\ProfileRegistryService;
use Noerd\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(TestCase::class, RefreshDatabase::class);

it('allows nothing without a signed-in person, whatever the gate says', function (): void {
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => true);
    Gate::define(AccessHelper::ACTION_GATE, fn(): bool => true);

    expect(AccessHelper::canReadObject(NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canWriteObject(NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canCreateObject(NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canDeleteObject(NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canAccessApp('ZZ_PROBE'))->toBeFalse()
        ->and(AccessHelper::canUseApp('ZZ_PROBE'))->toBeFalse()
        ->and(AccessHelper::canPerformAction('zz_action'))->toBeFalse();
});

it('allows nothing in a tenant the person does not belong to, whatever the gate says', function (): void {
    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create(), 'noerd');
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => true);
    Gate::define(AccessHelper::ACTION_GATE, fn(): bool => true);
    Gate::define(AccessHelper::APP_GATE, fn(): bool => true);
    $allowed = fn(): array => [AccessHelper::canReadObject(NoerdTenant::class), AccessHelper::canPerformAction('zz_action'), AccessHelper::canAccessApp('ZZ_PROBE')];

    expect($allowed())->toBe([true, true, true])
        ->and(inTenant(NoerdTenant::factory()->create(), $allowed))->toBe([false, false, false]);
});

it('allows nothing on an unknown model', function (): void {
    $user = NoerdUser::factory()->withExampleTenant()->create();
    $this->actingAs($user, 'noerd');

    expect(AccessHelper::canReadObject(null))->toBeFalse()
        ->and(AccessHelper::canWriteObject(null))->toBeFalse()
        ->and(AccessHelper::canReadObjectAs($user, (int) $user->selected_tenant_id, null))->toBeFalse();
});

it('allows nothing to a profile no gate gives a meaning', function (): void {
    app(ProfileRegistryService::class)->register('ZZ_LIMITED', 'Zz Limited');
    $user = createNoerdUserForApp('ZZ_PROBE', profile: 'ZZ_LIMITED');
    $tenantId = (int) $user->selected_tenant_id;
    $this->actingAs($user);

    expect(AccessHelper::canReadObject(NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canPerformAction('zz_action'))->toBeFalse()
        ->and(AccessHelper::canAccessApp('ZZ_PROBE'))->toBeFalse()
        ->and(AccessHelper::canUseApp('ZZ_PROBE'))->toBeFalse()
        ->and(AccessHelper::canReadObjectAs($user, $tenantId, NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canWriteObjectAs($user, $tenantId, NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canUseAppAs($user, $tenantId, 'ZZ_PROBE'))->toBeFalse();
});

it('lets a member without a profile work like a user', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $user = NoerdUser::factory()->create();
    $tenant->addMember($user, null);

    expect(AccessHelper::canWriteObjectAs($user, $tenant->id, NoerdTenant::class))->toBeTrue();
});

it('reaches only the accounts an administrator manages', function (): void {
    $noerdUserAdministrationService = app(NoerdUserAdministrationService::class);
    $admin = NoerdUser::factory()->adminUser()->create();
    $tenant = $admin->tenants()->sole();
    $member = NoerdUser::factory()->create();
    $tenant->addMember($member, Profile::User->value);
    $superAdmin = NoerdUser::factory()->superAdmin()->create();
    $tenant->addMember($superAdmin, Profile::User->value);
    $stranger = NoerdUser::factory()->withExampleTenant()->create();
    $status = function (?NoerdUser $as, int $id) use ($noerdUserAdministrationService): int {
        try {
            $noerdUserAdministrationService->authorizeTarget($as, $id);

            return 200;
        } catch (HttpException $exception) {
            return $exception->getStatusCode();
        }
    };

    expect($status($admin, $member->id))->toBe(200)
        ->and($status(null, $member->id))->toBe(403)
        ->and($status($member, $admin->id))->toBe(403)
        ->and($status($admin, 999999))->toBe(404)
        ->and($status($admin, $superAdmin->id))->toBe(403)
        ->and($status($admin, $stranger->id))->toBe(403)
        ->and($status($superAdmin, $stranger->id))->toBe(200);
});

it('refuses to set a password', function (bool $superAdmin, bool $ownAccount, bool $passwordLogin): void {
    config(['noerd.features.password_login' => $passwordLogin]);
    $admin = NoerdUser::factory()->adminUser()->create();
    $admin->forceFill(['super_admin' => $superAdmin])->save();
    $member = NoerdUser::factory()->create();
    $admin->tenants()->sole()->addMember($member, Profile::User->value);
    $target = $ownAccount ? $admin : $member;

    expect(fn() => app(NoerdUserAdministrationService::class)->setPassword($admin, $target, 'after'))->toThrow(HttpException::class)
        ->and(Hash::check('after', $target->fresh()->password))->toBeFalse();
})->with([
    'as a tenant admin' => [false, false, true],
    'of the own account' => [true, true, true],
    'while the password login is off' => [true, false, false],
]);

it('refuses to delete an account', function (bool $superAdmin, string $target): void {
    $admin = NoerdUser::factory()->adminUser()->create();
    $admin->forceFill(['super_admin' => $superAdmin])->save();
    $accounts = ['own' => $admin, 'member' => NoerdUser::factory()->create(), 'super admin' => NoerdUser::factory()->superAdmin()->create()];

    expect(fn() => app(NoerdUserAdministrationService::class)->deleteAccount($admin, $accounts[$target]))->toThrow(HttpException::class)
        ->and($accounts[$target]->fresh())->toBeInstanceOf(NoerdUser::class);
})->with([
    'as a tenant admin' => [false, 'member'],
    'of the acting super admin' => [true, 'own'],
    'of another super admin' => [true, 'super admin'],
]);

it('proves the administrator in every call of a setup page, whatever its route checks', function (): void {
    $controller = new class extends SetupController {
        public function index(): string
        {
            return 'open';
        }
    };
    $this->actingAs(createNoerdUserForApp('ZZSETUP', profile: Profile::User));

    expect(fn() => $controller->callAction('index', []))->toThrow(HttpException::class);

    $this->actingAs(createNoerdUserForApp('ZZSETUP', profile: Profile::Admin));

    expect($controller->callAction('index', []))->toBe('open');
});
