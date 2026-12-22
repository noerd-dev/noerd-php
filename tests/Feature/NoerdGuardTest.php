<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Listeners\InitializeTenantSession;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Providers\NoerdServiceProvider;
use Noerd\Services\NoerdUserProviderService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function zzRegisterNoerdGuard(): void
{
    $provider = new NoerdServiceProvider(app());
    (new ReflectionMethod($provider, 'registerNoerdGuard'))->invoke($provider);
}

describe('guard registration', function (): void {
    it('registers the guard, its provider and its password broker', function (): void {
        expect(config('auth.guards.noerd'))->toBe(['driver' => 'session', 'provider' => 'noerd_users'])
            ->and(config('auth.providers.noerd_users'))->toBe(['driver' => NoerdUserProviderService::DRIVER, 'model' => NoerdUser::class])
            ->and(config('auth.passwords.noerd_users'))->toMatchArray(['provider' => 'noerd_users', 'table' => 'password_reset_tokens']);
    });

    it('keeps the guard, provider and broker a host defines', function (): void {
        $guard = ['driver' => 'session', 'provider' => 'users'];
        $provider = ['driver' => 'eloquent', 'model' => 'App\Models\HostUser'];
        $broker = ['provider' => 'users', 'table' => 'host_reset_tokens', 'expire' => 30, 'throttle' => 30];
        config(['auth.guards.noerd' => $guard, 'auth.providers.noerd_users' => $provider, 'auth.passwords.noerd_users' => $broker]);

        zzRegisterNoerdGuard();

        expect(config('auth.guards.noerd'))->toBe($guard)
            ->and(config('auth.providers.noerd_users'))->toBe($provider)
            ->and(config('auth.passwords.noerd_users'))->toBe($broker);
    });

    it('leaves the default guard and broker to the host', function (): void {
        config(['auth.defaults.guard' => 'web', 'auth.defaults.passwords' => 'users']);

        zzRegisterNoerdGuard();

        expect(config('auth.defaults.guard'))->toBe('web')
            ->and(config('auth.defaults.passwords'))->toBe('users');
    });
});

describe('next to a host guard', function (): void {
    it('scopes and stamps by the person on the noerd guard while a host guard is the default', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();
        $tenantId = (int) $user->selected_tenant_id;
        NoerdTenant::factory()->create();
        $this->actingAs($user, 'noerd');
        $hostUser = NoerdUser::factory()->create();
        Auth::guard('web')->setUser($hostUser);
        Auth::shouldUse('web');

        expect(Auth::id())->toBe($hostUser->id)
            ->and(NoerdAuth::user()?->id)->toBe($user->id)
            ->and(NoerdLanguage::query()->pluck('tenant_id')->unique()->all())->toBe([$tenantId])
            ->and(NoerdLanguage::create(['code' => 'fr', 'name' => 'Français', 'sort_order' => 99])->tenant_id)->toBe($tenantId);
    });

    it('selects no tenant when somebody signs in on another guard', function (): void {
        $user = NoerdUser::factory()->create();
        $user->tenants()->attach(NoerdTenant::factory()->create()->id);

        (new InitializeTenantSession())->handle(new Login('web', $user, false));

        expect(TenantHelper::hasTenant())->toBeFalse();
    });

    it('issues reset tokens through its own broker, whatever the default broker', function (): void {
        config(['auth.defaults.passwords' => 'users']);
        $user = NoerdUser::factory()->create();

        $token = NoerdAuth::broker()->createToken($user);

        expect(NoerdAuth::broker()->tokenExists($user, $token))->toBeTrue();
    });

    it('answers nobody for a foreign account on the noerd guard', function (): void {
        $user = NoerdUser::factory()->create();

        NoerdAuth::guard()->setUser($user);
        expect(NoerdAuth::user())->toBe($user);

        NoerdAuth::guard()->setUser(new GenericUser(['id' => $user->id]));
        expect(NoerdAuth::user())->toBeNull();
    });
});
