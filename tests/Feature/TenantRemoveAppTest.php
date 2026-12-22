<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create();
    $this->zzApp = ensureTenantApp('ZZ_REMOVE');
    $this->tenant->assignApp($this->zzApp);
});

it('takes an app away once', function (): void {
    expect($this->tenant->removeApp($this->zzApp))->toBeTrue()
        ->and($this->tenant->removeApp($this->zzApp))->toBeFalse()
        ->and($this->tenant->tenantApps()->count())->toBe(0);
});

it('finds the app by its name in any case and by its id', function (): void {
    expect($this->tenant->removeApp('zz_remove'))->toBeTrue();

    $this->tenant->assignApp($this->zzApp);

    expect($this->tenant->removeApp($this->zzApp->id))->toBeTrue();
});

it('ignores an unknown id and refuses an unknown name', function (): void {
    expect($this->tenant->removeApp(999999))->toBeFalse()
        ->and(fn() => $this->tenant->removeApp('ZZ_MISSING'))->toThrow(InvalidArgumentException::class, 'ZZ_MISSING');
});

it('keeps the apps of other tenants', function (): void {
    $otherTenant = NoerdTenant::factory()->create();
    $otherTenant->assignApp($this->zzApp);

    $this->tenant->removeApp($this->zzApp);

    expect($otherTenant->tenantApps()->pluck('noerd_apps.id')->all())->toBe([$this->zzApp->id]);
});
