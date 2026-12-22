<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Noerd\Enums\Profile;
use Noerd\Events\TenantAppAssigned;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Services\ProfileRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A record whose key is not `id`. */
class ZzKeyedFixtureRecord extends Model
{
    use HasFactory;

    protected $primaryKey = 'zz_key';

    protected $guarded = [];

    protected static function newFactory(): ZzKeyedFixtureRecordFactory
    {
        return ZzKeyedFixtureRecordFactory::new();
    }
}

/** @extends Factory<ZzKeyedFixtureRecord> */
class ZzKeyedFixtureRecordFactory extends Factory
{
    protected $model = ZzKeyedFixtureRecord::class;

    public function definition(): array
    {
        return ['zz_key' => 7, 'name' => 'Zz Record', 'created_at' => now(), 'updated_at' => now()];
    }
}

class ZzDatedFixtureRecord extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = ['due_on' => 'date', 'sent_at' => 'datetime', 'paid_on' => 'immutable_date:d.m.Y'];

    protected static function newFactory(): ZzDatedFixtureRecordFactory
    {
        return ZzDatedFixtureRecordFactory::new();
    }
}

/** @extends Factory<ZzDatedFixtureRecord> */
class ZzDatedFixtureRecordFactory extends Factory
{
    protected $model = ZzDatedFixtureRecord::class;

    public function definition(): array
    {
        return ['due_on' => '2026-03-04', 'sent_at' => '2026-03-04 05:06:07', 'paid_on' => '2026-03-05'];
    }
}

it('creates the tenant app of a module key once, in the canonical shape', function (): void {
    $app = ensureTenantApp('zz-fixture');

    expect($app->name)->toBe('ZZ-FIXTURE')
        ->and($app->title)->toBe('Zz Fixture')
        ->and($app->route)->toBe('zz-fixture')
        ->and($app->is_active)->toBeTrue()
        ->and(ensureTenantApp('ZZ-FIXTURE', ['title' => 'Ignored'])->is($app))->toBeTrue()
        ->and(NoerdApp::query()->where('name', 'ZZ-FIXTURE')->sole()->title)->toBe('Zz Fixture');
});

it('takes attributes for a new tenant app row', function (): void {
    $app = ensureTenantApp('zz-routed', ['route' => 'zz.dashboard', 'title' => 'Zz Routed App']);

    expect($app->route)->toBe('zz.dashboard')
        ->and($app->title)->toBe('Zz Routed App');
});

it('creates a user on a fresh tenant that runs the app, with tenant and app selected', function (): void {
    Event::fake([TenantAppAssigned::class]);

    $user = createNoerdUserForApp('zz-fixture', ['name' => 'Zz Tenant'], Profile::Admin);
    $tenant = $user->tenants()->sole();

    expect($tenant->name)->toBe('Zz Tenant')
        ->and($tenant->pivot->profile_key)->toBe(Profile::Admin->value)
        ->and($user->fresh()->selected_tenant_id)->toBe($tenant->id)
        ->and($tenant->tenantApps()->where('name', 'ZZ-FIXTURE')->exists())->toBeTrue()
        ->and(TenantHelper::getSelectedTenantId())->toBe($tenant->id)
        ->and(TenantHelper::getSelectedApp())->toBe('ZZ-FIXTURE')
        ->and(auth(NoerdAuth::GUARD)->check())->toBeFalse();

    Event::assertDispatched(
        TenantAppAssigned::class,
        fn(TenantAppAssigned $event): bool => $event->tenantId === $tenant->id && $event->appName === 'ZZ-FIXTURE',
    );
});

it('attaches the user under a module profile key or without a profile', function (): void {
    app(ProfileRegistryService::class)->register('ZZ_MODULE_PROFILE', 'Zz Module Profile');

    $withKey = createNoerdUserForApp('zz-fixture', [], 'ZZ_MODULE_PROFILE');
    $without = createNoerdUserForApp('zz-fixture');

    expect(DB::table('noerd_tenant_user')->where('user_id', $withKey->id)->value('profile_key'))->toBe('ZZ_MODULE_PROFILE')
        ->and(DB::table('noerd_tenant_user')->where('user_id', $without->id)->value('profile_key'))->toBeNull()
        ->and($withKey->tenants()->sole()->is($without->tenants()->sole()))->toBeFalse();
});

it('authenticates the user on the noerd guard and lets the tenant use the app', function (): void {
    $user = actingAsNoerdUserForApp('zz-fixture');

    expect(auth(NoerdAuth::GUARD)->id())->toBe($user->id)
        ->and(auth()->id())->toBe($user->id)
        ->and(AccessHelper::canUseApp('ZZ-FIXTURE'))->toBeTrue()
        ->and(AccessHelper::canUseApp('ZZ-ELSEWHERE'))->toBeFalse();
});

it('refuses a profile key nobody registered', function (): void {
    expect(fn() => createNoerdUserForApp('zz-fixture', [], 'ZZ_UNREGISTERED_PROFILE'))
        ->toThrow(InvalidArgumentException::class, 'ZZ_UNREGISTERED_PROFILE');
});

it('answers a detail payload without the key of the record and its timestamps', function (): void {
    $payload = validDetailPayload(ZzKeyedFixtureRecord::class, ['name' => 'Zz Override']);

    expect($payload)->toBe(['name' => 'Zz Override']);
});

it('writes the dates of a detail payload as the gateway takes them', function (): void {
    $payload = validDetailPayload(ZzDatedFixtureRecord::class);

    expect($payload)->toBe(['due_on' => '2026-03-04', 'sent_at' => '2026-03-04 05:06:07', 'paid_on' => '2026-03-05'])
        ->and(validator($payload, ['due_on' => 'date_format:Y-m-d', 'paid_on' => 'date_format:Y-m-d', 'sent_at' => 'date'])->passes())->toBeTrue();
});
