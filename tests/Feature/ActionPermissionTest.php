<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Noerd\Enums\Profile;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdUser;
use Noerd\Services\ActionPermissionRegistryService;
use Noerd\Tests\Support\CreatesProfileUsers;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, CreatesProfileUsers::class);

it('allows every action to a regular user while no gate is defined', function (?string $action): void {
    $this->actingAs($this->createNoerdUserWithProfile(Profile::User));

    expect(AccessHelper::canPerformAction($action))->toBeTrue();
})->with(['a named action' => 'zz_start_run', 'no action' => null, 'an empty name' => '']);

it('lets a defined gate decide alone', function (): void {
    $this->actingAs($this->createNoerdUserWithProfile(Profile::User));
    Gate::define(AccessHelper::ACTION_GATE, fn(?NoerdUser $user, string $actionKey): bool => $actionKey === 'zz_start_run');

    expect(AccessHelper::canPerformAction('zz_start_run'))->toBeTrue()
        ->and(AccessHelper::canPerformAction('zz_cancel_run'))->toBeFalse();
});

it('guards a route behind a named action', function (): void {
    Route::post('/zz-start-run', fn(): string => 'started')->middleware('noerd.action:zz_start_run');
    Route::post('/zz-cancel-run', fn(): string => 'canceled')->middleware('noerd.action:zz_cancel_run');
    $this->actingAs($this->createNoerdUserWithProfile(Profile::User));
    Gate::define(AccessHelper::ACTION_GATE, fn(?NoerdUser $user, string $actionKey): bool => $actionKey === 'zz_start_run');

    $this->post('/zz-start-run')->assertOk()->assertSee('started');
    $this->post('/zz-cancel-run')->assertForbidden();
});

it('catalogs the registered actions sorted by key', function (): void {
    $actionPermissionRegistryService = app(ActionPermissionRegistryService::class);
    $actionPermissionRegistryService->register('zz_start_run', 'Start Run');
    $actionPermissionRegistryService->register('zz_merge_accounts', 'Merge Accounts');

    expect(app(ActionPermissionRegistryService::class)->all())->toBe([
        'zz_merge_accounts' => 'Merge Accounts',
        'zz_start_run' => 'Start Run',
    ]);
});

it('refuses an action key that is not snake_case', function (string $key): void {
    expect(fn() => app(ActionPermissionRegistryService::class)->register($key, 'Zz Run'))->toThrow(InvalidArgumentException::class);
})->with(['with a dot' => 'zz.start_run', 'with a hyphen' => 'zz-start-run', 'with capitals' => 'Zz_Run']);
