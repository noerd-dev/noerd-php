<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->first, $this->second] = NoerdTenant::factory()->count(2)->create();
    $this->user = NoerdUser::factory()->create();
    Route::middleware('noerd')->get('/zz-tenant', fn(): array => ['tenant' => TenantHelper::currentTenantId(), 'app' => TenantHelper::getSelectedApp()]);
    $this->actingAs($this->user);
});

it('keeps the selected tenant and app of a member', function (): void {
    $this->user->tenants()->attach([$this->first->id, $this->second->id]);
    TenantHelper::setSelectedTenantId($this->second->id);
    TenantHelper::setSelectedApp('ZZAPP');

    $this->get('/zz-tenant')->assertExactJson(['tenant' => $this->second->id, 'app' => 'ZZAPP']);
});

it('moves a person on to a remaining tenant, without the app they were in', function (bool $superAdmin): void {
    $this->user->forceFill(['super_admin' => $superAdmin])->save();
    $this->user->tenants()->attach([$this->first->id, $this->second->id]);
    TenantHelper::setSelectedTenantId($this->second->id);
    TenantHelper::setSelectedApp('ZZAPP');

    $this->user->tenants()->detach($this->second->id);

    $this->get('/zz-tenant')->assertExactJson(['tenant' => $this->first->id, 'app' => null]);
})->with(['a regular user' => [false], 'a super admin' => [true]]);

it('leaves nobody in a tenant they are no member of', function (bool $superAdmin): void {
    $this->user->forceFill(['super_admin' => $superAdmin])->save();
    TenantHelper::setSelectedTenantId($this->first->id);

    $this->get('/zz-tenant')->assertExactJson(['tenant' => null, 'app' => null]);
})->with(['a regular user' => [false], 'a super admin' => [true]]);
