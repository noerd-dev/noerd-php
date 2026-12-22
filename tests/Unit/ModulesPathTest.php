<?php

declare(strict_types=1);

use Noerd\Helpers\ModulesPath;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('names app-modules below the project root by default', function (): void {
    config(['noerd.generators.modules_path' => null]);

    expect(ModulesPath::relative())->toBe('app-modules')
        ->and(ModulesPath::absolute())->toBe(base_path('app-modules'))
        ->and(ModulesPath::absolute('crm/src'))->toBe(base_path('app-modules/crm/src'));
});

it('takes the configured folder without its slashes', function (): void {
    config(['noerd.generators.modules_path' => '/packages/']);

    expect(ModulesPath::relative())->toBe('packages')
        ->and(ModulesPath::absolute())->toBe(base_path('packages'))
        ->and(ModulesPath::absolute('/crm'))->toBe(base_path('packages/crm'));
});
