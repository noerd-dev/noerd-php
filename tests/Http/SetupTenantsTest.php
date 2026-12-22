<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

beforeEach(function (): void {
    $this->admin = NoerdUser::factory()->adminUser()->create();
    $this->tenant = $this->admin->tenants()->first();
    $this->actingAs($this->admin);
    $this->writeTenantScreens();
});

describe('tenants', function (): void {
    it('lists the administered tenants only', function (): void {
        NoerdTenant::factory()->create(['name' => 'Foreign Inc.']);

        $this->get(route('noerd.tenants.index'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/TenantsList')
                ->has('list.rows', 1)
                ->where('list.rows.0.id', (string) $this->tenant->id));
    });

    it('offers no deletion on the form of a tenant', function (): void {
        $this->get(route('noerd.tenants.edit', ['modelId' => $this->tenant->id]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/TenantDetail')
                ->where('detail.record.name', $this->tenant->name)
                ->where('detail.page.canDelete', false)
                ->where('detail.page.actions', []));
    });

    it('renames an administered tenant', function (): void {
        $this->put(route('noerd.tenants.update', ['modelId' => $this->tenant->id]), ['record' => ['name' => 'Renamed GmbH']])->assertRedirect();

        expect($this->tenant->fresh()->name)->toBe('Renamed GmbH');
    });

    it('refuses a tenant the person is only a member of', function (): void {
        $foreign = NoerdTenant::factory()->create(['name' => 'Foreign Inc.']);
        $foreign->addMember($this->admin, Profile::User->value);

        $this->get(route('noerd.tenants.edit', ['modelId' => $foreign->id]))->assertNotFound();
        $this->put(route('noerd.tenants.update', ['modelId' => $foreign->id]), ['record' => ['name' => 'Taken']])->assertNotFound();

        expect($foreign->fresh()->name)->toBe('Foreign Inc.');
    });

    it('neither creates nor deletes a tenant', function (): void {
        $this->post(route('noerd.tenants.index'), ['record' => ['name' => 'Sneaky']])->assertMethodNotAllowed();
        $this->delete(route('noerd.tenants.update', ['modelId' => $this->tenant->id]))->assertMethodNotAllowed();

        expect(NoerdTenant::query()->where('name', 'Sneaky')->exists())->toBeFalse()
            ->and($this->tenant->fresh())->not->toBeNull();
    });
});

describe('the apps of the tenant', function (): void {
    beforeEach(function (): void {
        $this->first = NoerdApp::factory()->create(['title' => 'Alpha', 'name' => 'ALPHA']);
        $this->second = NoerdApp::factory()->create(['title' => 'Beta', 'name' => 'BETA']);
        $this->spare = NoerdApp::factory()->create(['title' => 'Gamma', 'name' => 'GAMMA']);
        $this->tenant->assignApp($this->first);
        $this->tenant->assignApp($this->second);
    });

    it('shows the assigned apps and offers even a super admin none to install or remove', function (): void {
        $this->admin->forceFill(['super_admin' => true])->save();

        $this->get(route('noerd.tenant-apps'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/setup/TenantApps')
                ->where('assigned.0.title', 'Alpha')
                ->where('assigned.1.title', 'Beta')
                ->missing('available')
                ->where('urls', fn($urls) => array_keys(collect($urls)->all()) === ['hidden', 'order']));
    });

    it('hides and shows an assigned app and answers any other with 404', function (): void {
        $this->postJson(route('noerd.tenant-apps.hidden'), ['app' => $this->first->id])->assertOk();
        expect((bool) $this->tenant->tenantApps()->whereKey($this->first->id)->first()->pivot->is_hidden)->toBeTrue();

        $this->post(route('noerd.tenant-apps.hidden'), ['app' => $this->first->id]);
        expect((bool) $this->tenant->tenantApps()->whereKey($this->first->id)->first()->pivot->is_hidden)->toBeFalse();

        $this->post(route('noerd.tenant-apps.hidden'), ['app' => $this->spare->id])->assertNotFound();
    });

    it('orders the assigned apps and ignores any other', function (): void {
        $this->post(route('noerd.tenant-apps.order'), ['apps' => [$this->second->id, $this->spare->id, $this->first->id]])->assertRedirect();

        expect($this->tenant->tenantApps()->pluck('name')->all())->toBe(['BETA', 'ALPHA'])
            ->and($this->tenant->tenantApps()->whereKey($this->spare->id)->exists())->toBeFalse();
    });

    it('refuses every change to a person who administers nothing', function (string $route): void {
        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());

        $this->post(route($route), ['app' => $this->first->id])->assertForbidden();
    })->with(['noerd.tenant-apps.hidden', 'noerd.tenant-apps.order']);
});
