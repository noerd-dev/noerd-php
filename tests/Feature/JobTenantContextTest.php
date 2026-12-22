<?php

declare(strict_types=1);

use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdLogin;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantContextService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

class ZzContextJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** @var list<array{tenant: ?int, system: bool}> */
    public static array $seen = [];

    /**
     * A pending dispatch queues when it is destroyed, so it never leaves the context it was made in.
     */
    public static function now(): void
    {
        self::dispatch();
    }

    public function handle(): void
    {
        self::$seen[] = ['tenant' => TenantContextService::current(), 'system' => TenantContextService::isSystem()];
    }
}

beforeEach(function (): void {
    ZzContextJob::$seen = [];
});

it('runs a job dispatched in a tenant in that tenant', function (): void {
    $tenantId = (int) NoerdTenant::factory()->create()->getKey();

    TenantContextService::run($tenantId, ZzContextJob::now(...));

    expect(ZzContextJob::$seen)->toBe([['tenant' => $tenantId, 'system' => false]]);
});

it('runs a job dispatched in system mode in system mode, never in the tenant of the person', function (): void {
    $user = actingAsNoerdUserForApp('ZZJOB');
    $tenantId = (int) $user->selected_tenant_id;

    TenantContextService::run($tenantId, fn() => TenantContextService::system(ZzContextJob::now(...)));
    TenantContextService::system(ZzContextJob::now(...));

    expect(ZzContextJob::$seen)->toBe([
        ['tenant' => null, 'system' => true],
        ['tenant' => null, 'system' => true],
    ]);
});

it('runs a job of a signed-in person in the tenant they selected', function (): void {
    $user = actingAsNoerdUserForApp('ZZJOB');

    ZzContextJob::now();

    expect(ZzContextJob::$seen)->toBe([['tenant' => (int) $user->selected_tenant_id, 'system' => false]]);
});

it('never signs a person in through a remember cookie when a host route dispatches a job', function (): void {
    $user = NoerdUser::factory()->withExampleTenant()->create();
    $user->forceFill(['remember_token' => 'zz-remember'])->save();
    Route::middleware('web')->get('/zz-host-dispatch', function (): string {
        ZzContextJob::now();

        return 'ok';
    });

    $this->withCookie(NoerdAuth::guard()->getRecallerName(), $user->getKey() . '|zz-remember|' . $user->getAuthPassword())
        ->get('/zz-host-dispatch')
        ->assertOk();

    expect(ZzContextJob::$seen)->toBe([['tenant' => null, 'system' => false]])
        ->and(NoerdLogin::query()->count())->toBe(0)
        ->and(NoerdAuth::guard()->hasUser())->toBeFalse();
});

it('gives the tenant around a job back once the job ended', function (): void {
    [$outer, $inner] = NoerdTenant::factory()->count(2)->create()->modelKeys();

    TenantContextService::run($outer, function () use ($outer, $inner): void {
        TenantContextService::enterJob(1, $inner);
        expect(TenantHelper::currentTenantId())->toBe($inner);

        TenantContextService::enterJob(2, null);
        expect(TenantHelper::currentTenantId())->toBe($inner);
        TenantContextService::leaveJob(2);

        TenantContextService::leaveJob(1);
        expect(TenantHelper::currentTenantId())->toBe($outer);

        // A failing job reports its end twice.
        TenantContextService::leaveJob(1);
        expect(TenantHelper::currentTenantId())->toBe($outer);
    });

    expect(TenantHelper::currentTenantId())->toBeNull();
});

it('forgets the tenant of each request a long-running worker serves', function (): void {
    $worker = app();
    $callbacks = fn(): int => count((fn(): array => $this->terminatingCallbacks)->call($worker));
    $before = $callbacks();

    try {
        foreach ([1, 2, 3] as $tenantId) {
            $request = clone $worker;
            Container::setInstance($request);
            $request->instance('app', $request);
            $request->instance(Container::class, $request);
            $request->forgetInstance(TenantContextService::class);
            TenantContextService::set($tenantId);

            $request->terminate();

            expect(TenantContextService::current())->toBeNull();
        }
    } finally {
        Container::setInstance($worker);
    }

    expect($callbacks())->toBe($before);
});
