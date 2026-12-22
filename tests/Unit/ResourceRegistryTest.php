<?php

declare(strict_types=1);

use Noerd\Helpers\LayoutFields;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('answers the model and the morph class of a resource key, and the key of a model', function (): void {
    $resourceRegistry = app(ResourceRegistry::class);

    expect($resourceRegistry->modelOf('noerd_tenant'))->toBe(NoerdTenant::class)
        ->and($resourceRegistry->morphOf('noerd_tenant'))->toBe((new NoerdTenant())->getMorphClass())
        ->and($resourceRegistry->keyOfModel(NoerdTenant::class))->toBe('noerd_tenant')
        ->and($resourceRegistry->keyOfModel('\\' . NoerdLanguage::class))->toBe('noerd_language')
        ->and($resourceRegistry->keyOfModel(LayoutFields::class))->toBeNull();
});

it('refuses a key no resource declares', function (): void {
    expect(fn() => app(ResourceRegistry::class)->modelOf('zz_no_such_resource'))
        ->toThrow(InvalidArgumentException::class, 'zz_no_such_resource');
});
