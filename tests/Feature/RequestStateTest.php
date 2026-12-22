<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Services\RequestStateService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('reads a record anew once the container forgets its scoped instances', function (): void {
    $tenant = NoerdTenant::factory()->create();

    expect(NoerdSettings::forTenant($tenant->id)->exists)->toBeFalse();

    DB::table('noerd_settings')->insert(['tenant_id' => $tenant->id, 'currency' => 'CHF']);

    expect(NoerdSettings::forTenant($tenant->id)->exists)->toBeFalse();

    app()->forgetScopedInstances();

    expect(NoerdSettings::forTenant($tenant->id)->currency)->toBe('CHF');
});

it('keeps one bucket per name and forgets them separately', function (): void {
    $first = &RequestStateService::bucket('zz.first');
    $first['a'] = 1;
    $second = &RequestStateService::bucket('zz.second');
    $second['b'] = 2;

    RequestStateService::forget('zz.first');

    expect(RequestStateService::bucket('zz.first'))->toBe([])
        ->and(RequestStateService::bucket('zz.second'))->toBe(['b' => 2]);
});
