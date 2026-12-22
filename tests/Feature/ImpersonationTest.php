<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Enums\Profile;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Middleware\RefuseImpersonation;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Actions\LoginAsUser;
use Noerd\Services\ImpersonationService;
use Noerd\Services\SignInBlockerRegistryService;
use Noerd\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create();
    $this->admin = NoerdUser::factory()->create();
    $this->admin->tenants()->attach($this->tenant->id, ['profile_key' => Profile::Admin->value]);
    $this->member = NoerdUser::factory()->create();
    $this->member->tenants()->attach($this->tenant->id, ['profile_key' => Profile::User->value]);
    TenantHelper::setSelectedTenantId($this->tenant->id);
});

it('refuses an impersonation', function (Closure $change): void {
    expect(ImpersonationService::allows($this->admin, $this->member))->toBeTrue();

    $change->call($this);

    expect(ImpersonationService::allows($this->admin->fresh(), $this->member->fresh()))->toBeFalse();
})->with([
    'by a person who is no administrator' => [function (): void {
        $this->admin->tenants()->updateExistingPivot($this->tenant->id, ['profile_key' => Profile::User->value]);
    }],
    'of a person outside the tenant' => [function (): void {
        $this->member->tenants()->sync([NoerdTenant::factory()->create()->id]);
    }],
    'of the administrator themselves' => [function (): void {
        $this->member = $this->admin;
    }],
    'of a super admin' => [function (): void {
        $this->member->forceFill(['super_admin' => true])->save();
    }],
    'of a person whose sign-in is blocked' => [function (): void {
        app(SignInBlockerRegistryService::class)->register('zz.blocked', fn(NoerdUser $user): ?string => $user->is($this->member) ? 'Blocked' : null);
    }],
    'inside another impersonation' => [function (): void {
        session(['impersonating_from' => $this->admin->id]);
    }],
]);

it('signs nobody in as another user while the feature is off', function (): void {
    config(['noerd.features.impersonation' => false]);

    expect(ImpersonationService::allows($this->admin, $this->member))->toBeFalse()
        ->and(app(LoginAsUser::class)->unavailable($this->member))->toBe('Signing in as another user is switched off.');
});

it('refuses to start a forbidden impersonation without touching the session', function (): void {
    $this->actingAs($this->admin);

    expect(fn() => ImpersonationService::start(NoerdUser::factory()->create()))->toThrow(HttpException::class)
        ->and(NoerdAuth::id())->toBe($this->admin->id)
        ->and(ImpersonationService::active())->toBeFalse();
});

it('starts nothing for a guest', function (): void {
    expect(fn() => ImpersonationService::start($this->member))->toThrow(HttpException::class)
        ->and(NoerdAuth::check())->toBeFalse()
        ->and(ImpersonationService::active())->toBeFalse();
});

it('closes a route marked noerd.no-impersonation while an administrator is signed in as the person', function (): void {
    Route::middleware(['noerd', RefuseImpersonation::ALIAS])->get('zz/own-access', fn(): string => 'granted');
    $this->actingAs($this->admin, NoerdAuth::GUARD);

    $this->get('zz/own-access')->assertOk();

    ImpersonationService::start($this->member);

    $this->get('zz/own-access')->assertForbidden();
});

describe('the way back to the administrator', function (): void {
    beforeEach(function (): void {
        Route::middleware('noerd')->get('zz/any-page', fn(): string => 'page');
        $this->actingAs($this->admin, NoerdAuth::GUARD);
        ImpersonationService::start($this->member);
    });

    dataset('zz lost administrators', [
        'password changed' => [function (): void {
            $this->admin->update(['password' => 'another-password']);
        }],
        'administration withdrawn' => [function (): void {
            $this->admin->tenants()->updateExistingPivot($this->tenant->id, ['profile_key' => Profile::User->value]);
        }],
        'sign-in blocked' => [function (): void {
            app(SignInBlockerRegistryService::class)->register('zz.blocked', fn(NoerdUser $user): ?string => $user->is($this->admin) ? 'Blocked' : null);
        }],
        'account deleted' => [function (): void {
            NoerdUser::query()->whereKey($this->admin->id)->delete();
        }],
    ]);

    it('is closed to whoever signs in next in the same browser', function (bool $sameAccount): void {
        $next = $sameAccount ? $this->member : NoerdUser::factory()->create();
        NoerdAuth::guard()->forgetUser();
        NoerdAuth::guard()->login($next);

        expect(ImpersonationService::active())->toBeFalse();

        $this->post(route('noerd.impersonation.stop'))->assertForbidden();

        expect(NoerdAuth::id())->toBe($next->id);
    })->with(['another person' => [false], 'the impersonated person themselves' => [true]]);

    it('is closed to a session whose person is not the impersonated one', function (): void {
        $this->actingAs(NoerdUser::factory()->create(), NoerdAuth::GUARD);

        expect(fn() => ImpersonationService::stop())->toThrow(HttpException::class)
            ->and(ImpersonationService::active())->toBeFalse();
    });

    it('signs the session out on the next page once the administrator lost the right', function (Closure $change): void {
        $this->get('zz/any-page')->assertOk();
        $change->call($this);

        $this->get('zz/any-page')->assertRedirect(route('noerd.login'));

        expect(NoerdAuth::check())->toBeFalse()
            ->and(ImpersonationService::active())->toBeFalse();
    })->with('zz lost administrators');

    it('ends in a sign-out once the administrator lost the right', function (Closure $change): void {
        $change->call($this);

        ImpersonationService::stop();

        expect(NoerdAuth::check())->toBeFalse()
            ->and(ImpersonationService::active())->toBeFalse()
            ->and(TenantHelper::getSelectedTenantId())->toBeNull();
    })->with('zz lost administrators');
});
