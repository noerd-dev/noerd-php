<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Support\SessionKey;
use Noerd\Helpers\TenantHelper;
use Noerd\Middleware\FollowTenantSelection;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->first, $this->second] = NoerdTenant::factory()->count(2)->create();
    $this->user = NoerdUser::factory()->create();
    $this->user->tenants()->attach([$this->first->id, $this->second->id]);
    $this->user->selected_tenant_id = $this->first->id;
    $this->actingAs($this->user, 'noerd');

    $this->writes = 0;
    Route::middleware('noerd')->group(function (): void {
        Route::get('zz-follow', fn(): string => 'page');
        Route::post('zz-follow', function () {
            $this->writes++;

            return back();
        });
    });

    // The person switches in another tab while this page shows the first tenant.
    $this->user->setting->update(['selected_tenant_id' => $this->second->id]);
});

it('loads the start page of the selected tenant for a visit from a page of another one', function (): void {
    $this->get('/zz-follow', ['X-Inertia' => 'true', FollowTenantSelection::HEADER => (string) $this->first->id])
        ->assertConflict()
        ->assertHeader('X-Inertia-Location', route('noerd.apps', absolute: false));

    expect(session(SessionKey::FLASH_DATA))->toBe(['message' => "You now work in {$this->second->name}."]);
});

it('tells the person in their own language', function (): void {
    $this->user->setting->update(['locale' => 'de']);
    addTenantLanguage($this->second->id);

    $this->get('/zz-follow', ['X-Inertia' => 'true', FollowTenantSelection::HEADER => (string) $this->first->id])->assertConflict();

    expect(session(SessionKey::FLASH_DATA)['message'])->toBe(__('You now work in :company.', ['company' => $this->second->name], 'de'));
});

it('refuses a write from a frame of another tenant and names the page to load', function (): void {
    $this->postJson('/zz-follow', [], ['X-Noerd-Frame' => 'modal', FollowTenantSelection::HEADER => (string) $this->first->id])
        ->assertConflict()
        ->assertJson(['conflict' => true, 'location' => route('noerd.apps', absolute: false)])
        ->assertJsonPath('message', "You switched to {$this->second->name} in the meantime — nothing was saved.");

    expect($this->writes)->toBe(0);
});

it('lets a page of the selected tenant and a read in the background through', function (): void {
    $this->get('/zz-follow', ['X-Inertia' => 'true', FollowTenantSelection::HEADER => (string) $this->second->id])->assertOk();
    $this->getJson('/zz-follow', [FollowTenantSelection::HEADER => (string) $this->first->id])->assertOk();
    $this->postJson('/zz-follow', [], ['X-Noerd-Frame' => 'modal', FollowTenantSelection::HEADER => (string) $this->second->id]);

    expect($this->writes)->toBe(1);
});

it('lets the switcher on a page of another tenant switch', function (): void {
    $third = NoerdTenant::factory()->create();
    $this->user->tenants()->attach($third->id);

    $this->post(route('noerd.tenants.switch'), ['tenant' => $third->id], [FollowTenantSelection::HEADER => (string) $this->first->id])
        ->assertRedirect();

    expect(TenantHelper::getSelectedTenantId())->toBe($third->id);
});

it('switches to a tenant of the person and opens a page there in one step', function (): void {
    $third = NoerdTenant::factory()->create();
    $this->user->tenants()->attach($third->id);

    $this->postJson(route('noerd.tenants.switch-and-open'), ['tenant' => $third->id, 'path' => '/zz-follow'], ['X-Noerd-Frame' => 'modal', FollowTenantSelection::HEADER => (string) $this->first->id])
        ->assertOk()
        ->assertExactJson(['flash' => null, 'redirect' => '/zz-follow', 'close' => true]);

    expect(TenantHelper::getSelectedTenantId())->toBe($third->id);
});

it('switches only to a tenant of the person and opens only a page of the own host', function (): void {
    $foreign = NoerdTenant::factory()->create();

    $this->postJson(route('noerd.tenants.switch-and-open'), ['tenant' => $foreign->id], ['X-Noerd-Frame' => 'modal'])->assertForbidden();
    $this->postJson(route('noerd.tenants.switch-and-open'), ['tenant' => $this->first->id, 'path' => '//evil.example/x'], ['X-Noerd-Frame' => 'modal'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('path');

    expect(TenantHelper::getSelectedTenantId())->toBe($this->second->id);
});
