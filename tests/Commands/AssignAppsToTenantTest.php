<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Noerd\Events\TenantAppAssigned;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return list<int>
 */
function zzAssignedAppIds(NoerdTenant $tenant): array
{
    return $tenant->tenantApps()->pluck('noerd_apps.id')->sort()->values()->all();
}

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create(['name' => 'Zz Bakery']);
    $this->appA = ensureTenantApp('ZZ_APP_A');
    $this->appB = ensureTenantApp('ZZ_APP_B');

    $writtenBefore = count(ProvisioningMigration::written());
    $this->writtenMigrations = fn(): array => array_slice(ProvisioningMigration::written(), $writtenBefore);
});

afterEach(function (): void {
    forgetWrittenProvisioningMigrations();
});

describe('the interactive selection', function (): void {
    it('assigns the selected apps', function (): void {
        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => [(string) $this->tenant->id]])
            ->expectsQuestion('Select apps to assign:', [$this->appA->id, $this->appB->id])
            ->assertSuccessful();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appA->id, $this->appB->id]);
    });

    it('removes the deselected apps', function (): void {
        $this->tenant->assignApp($this->appA);
        $this->tenant->assignApp($this->appB);

        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => [(string) $this->tenant->id]])
            ->expectsQuestion('Select apps to assign:', [$this->appB->id])
            ->assertSuccessful();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appB->id]);
    });

    it('announces only the newly assigned apps', function (): void {
        $this->tenant->assignApp($this->appA);
        Event::fake([TenantAppAssigned::class]);

        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => [(string) $this->tenant->id]])
            ->expectsQuestion('Select apps to assign:', [$this->appA->id, $this->appB->id])
            ->assertSuccessful();

        Event::assertDispatchedTimes(TenantAppAssigned::class, 1);
        Event::assertDispatched(
            TenantAppAssigned::class,
            fn(TenantAppAssigned $event): bool => $event->tenantId === $this->tenant->id && $event->appName === 'ZZ_APP_B',
        );
    });

    it('changes nothing when the selection stays the same', function (): void {
        $this->tenant->assignApp($this->appA);

        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => ['Zz Bakery']])
            ->expectsQuestion('Select apps to assign:', [$this->appA->id])
            ->expectsOutput('No changes were made.')
            ->assertSuccessful()
            ->run();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appA->id]);
    });

    it('takes the only tenant without asking and does not name it', function (): void {
        $this->tenant->assignApp($this->appB);

        $this->artisan('noerd:assign-apps-to-tenant')
            ->expectsQuestion('Select apps to assign:', [$this->appA->id])
            ->expectsOutput('ZZ_APP_A assigned.')
            ->expectsOutput('ZZ_APP_B removed.')
            ->doesntExpectOutputToContain('Zz Bakery')
            ->assertSuccessful();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appA->id]);
    });

    it('asks for the tenant and names it while there are several', function (): void {
        $other = NoerdTenant::factory()->create(['name' => 'Zz Brewery']);

        $this->artisan('noerd:assign-apps-to-tenant')
            ->expectsQuestion('Select a tenant:', $other->id)
            ->expectsQuestion('Select apps to assign:', [$this->appA->id])
            ->expectsOutput('ZZ_APP_A assigned to Zz Brewery.')
            ->assertSuccessful();

        expect(zzAssignedAppIds($other))->toBe([$this->appA->id])
            ->and(zzAssignedAppIds($this->tenant))->toBe([]);
    });

    it('finds the tenant by a search while there are more than ten', function (): void {
        NoerdTenant::factory()->count(10)->sequence(fn($sequence): array => ['name' => "Zz Filler {$sequence->index}"])->create();

        $this->artisan('noerd:assign-apps-to-tenant')
            ->expectsQuestion('Select a tenant:', 'bake')
            ->expectsQuestion('Select a tenant:', (string) $this->tenant->id)
            ->expectsQuestion('Select apps to assign:', [$this->appB->id])
            ->assertSuccessful()
            ->run();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appB->id]);
    });

    it('refuses a tenant it cannot ask about', function (string $tenant, string $reason): void {
        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => [$tenant]])
            ->expectsOutputToContain($reason)
            ->assertFailed();
    })->with([
        'every tenant' => ['all', 'works on one tenant'],
        'an unknown name' => ['Nobody', 'No tenant named "Nobody"'],
    ]);

    it('refuses to ask without an active app', function (): void {
        NoerdApp::query()->update(['is_active' => false]);

        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => [(string) $this->tenant->id]])
            ->expectsOutput('No active apps found.')
            ->assertFailed();
    });
});

describe('the options', function (): void {
    it('assigns the named apps in any case and keeps the others', function (): void {
        $this->tenant->assignApp($this->appB);

        $this->artisan('noerd:assign-apps-to-tenant', [
            '--tenant' => ['Zz Bakery'],
            '--apps' => ['zz_app_a'],
            '--no-interaction' => true,
        ])->assertSuccessful();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appA->id, $this->appB->id]);
    });

    it('removes the apps of --remove', function (): void {
        $this->tenant->assignApp($this->appA);
        $this->tenant->assignApp($this->appB);

        $this->artisan('noerd:assign-apps-to-tenant', [
            '--tenant' => [(string) $this->tenant->id],
            '--remove' => ['ZZ_APP_A'],
            '--no-interaction' => true,
        ])->assertSuccessful();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appB->id]);
    });

    it('assigns to every tenant with all and hides the apps of --hidden', function (): void {
        $other = NoerdTenant::factory()->create();

        $this->artisan('noerd:assign-apps-to-tenant', [
            '--tenant' => ['all'],
            '--apps' => ['ZZ_APP_A', 'ZZ_APP_B'],
            '--hidden' => ['ZZ_APP_B'],
            '--no-interaction' => true,
        ])->assertSuccessful();

        $hidden = fn(NoerdTenant $tenant): array => $tenant->tenantApps()->get()
            ->mapWithKeys(fn(NoerdApp $app): array => [$app->name => (bool) $app->pivot->is_hidden])->all();

        expect($hidden($this->tenant))->toEqualCanonicalizing(['ZZ_APP_A' => false, 'ZZ_APP_B' => true])
            ->and($hidden($other))->toEqualCanonicalizing(['ZZ_APP_A' => false, 'ZZ_APP_B' => true]);
    });

    it('takes the only tenant in a non-interactive run', function (): void {
        $this->artisan('noerd:assign-apps-to-tenant', ['--apps' => ['ZZ_APP_A'], '--no-interaction' => true])
            ->expectsOutput('ZZ_APP_A assigned.')
            ->assertSuccessful();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appA->id]);
    });

    it('refuses to guess between several tenants in a non-interactive run', function (): void {
        NoerdTenant::factory()->create();

        $this->artisan('noerd:assign-apps-to-tenant', ['--apps' => ['ZZ_APP_A'], '--no-interaction' => true])
            ->expectsOutputToContain('pass --tenant')
            ->assertFailed();

        expect(zzAssignedAppIds($this->tenant))->toBe([]);
    });

    it('changes nothing when an option does not fit', function (array $options, string $reason): void {
        $this->artisan('noerd:assign-apps-to-tenant', [...$options, '--no-interaction' => true])
            ->expectsOutputToContain($reason)
            ->assertFailed();

        expect(zzAssignedAppIds($this->tenant))->toBe([]);
    })->with([
        'an unknown tenant id' => [
            ['--tenant' => ['99999'], '--apps' => ['ZZ_APP_A']],
            'No tenant with id 99999 on this system',
        ],
        'an unknown app' => [
            ['--tenant' => ['Zz Bakery'], '--apps' => ['ZZ_APP_A', 'ZZ_NOPE']],
            'Unknown or inactive app(s): ZZ_NOPE',
        ],
        'a hidden app that is not assigned' => [
            ['--tenant' => ['all'], '--apps' => ['ZZ_APP_A'], '--hidden' => ['ZZ_APP_B']],
            '--hidden names apps that --apps does not assign',
        ],
    ]);

    it('fails while there is no tenant', function (array $options): void {
        $this->tenant->delete();

        $this->artisan('noerd:assign-apps-to-tenant', $options)
            ->expectsOutputToContain('No tenants found.')
            ->assertFailed();
    })->with([
        'interactive' => [[]],
        'every tenant' => [['--tenant' => ['all'], '--apps' => ['ZZ_APP_A']]],
    ]);
});

describe('--migration', function (): void {
    it('writes a migration that assigns the app to the tenant by its name', function (): void {
        $this->artisan('noerd:assign-apps-to-tenant', [
            '--tenant' => [(string) $this->tenant->id],
            '--apps' => ['ZZ_APP_A'],
            '--migration' => true,
            '--no-interaction' => true,
        ])->assertSuccessful();

        $files = ($this->writtenMigrations)();

        expect($files)->toHaveCount(1)
            ->and(File::get($files[0]))->toContain("'Zz Bakery'")
            ->and(zzAssignedAppIds($this->tenant))->toBe([]);

        $this->artisan('migrate', ['--path' => $files[0], '--realpath' => true])->assertSuccessful();

        expect(zzAssignedAppIds($this->tenant))->toBe([$this->appA->id]);
    });

    it('writes a selection this system need not hold', function (string $tenant, string $written): void {
        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => [$tenant], '--apps' => ['ZZ_APP_A'], '--migration' => true])
            ->assertSuccessful();

        $files = ($this->writtenMigrations)();

        expect($files)->toHaveCount(1)
            ->and(File::get($files[0]))->toContain($written)
            ->and(zzAssignedAppIds($this->tenant))->toBe([]);
    })->with([
        'every tenant' => ['all', "'all'"],
        'a name of another system' => ['Zz Elsewhere', "'Zz Elsewhere'"],
    ]);

    it('refuses an id it cannot turn into a name', function (): void {
        $this->artisan('noerd:assign-apps-to-tenant', ['--tenant' => ['99999'], '--apps' => ['ZZ_APP_A'], '--migration' => true])
            ->expectsOutputToContain('name it instead')
            ->assertFailed();

        expect(($this->writtenMigrations)())->toBe([]);
    });
});
