<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Services\ProfileRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('offers the built-in profiles', function (): void {
    expect(app(ProfileRegistryService::class)->options())->toBe([
        Profile::Admin->value => Profile::Admin->label(),
        Profile::User->value => Profile::User->label(),
    ]);
});

it('appends the registered profiles with their labels', function (string|Closure $label): void {
    app(ProfileRegistryService::class)->register('ZZ_MODULE_PROFILE', $label);
    $profileRegistryService = app(ProfileRegistryService::class);

    expect(array_key_last($profileRegistryService->options()))->toBe('ZZ_MODULE_PROFILE')
        ->and($profileRegistryService->get('ZZ_MODULE_PROFILE'))->toBe('Zz Module Profile')
        ->and($profileRegistryService->get('ZZ_UNKNOWN'))->toBeNull();
})->with(['a text' => ['Zz Module Profile'], 'a closure' => [fn(): Closure => fn(): string => 'Zz Module Profile']]);

it('labels the badge of a person by their registered profile', function (): void {
    app(ProfileRegistryService::class)->register('ZZ_MODULE_PROFILE', 'Zz Module Profile');

    expect(createNoerdUserForApp('ZZ_PROBE', profile: 'ZZ_MODULE_PROFILE')->profile_for_tenant['badge'])->toBe('Zz Module Profile');
});
