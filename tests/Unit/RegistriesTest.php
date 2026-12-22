<?php

declare(strict_types=1);

use Noerd\Contracts\DynamicNavigationProviderContract;
use Noerd\Data\FieldTypeDefinition;
use Noerd\Services\DynamicNavigationRegistryService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('finds a navigation provider by its type', function (): void {
    $dynamicNavigationRegistryService = new DynamicNavigationRegistryService();
    $provider = new class implements DynamicNavigationProviderContract {
        public function type(): string
        {
            return 'zz-type';
        }

        public function items(): array
        {
            return [];
        }
    };
    $dynamicNavigationRegistryService->register($provider);

    expect($dynamicNavigationRegistryService->get('zz-type'))->toBe($provider)
        ->and($dynamicNavigationRegistryService->get('zz-unknown'))->toBeNull();
});

it('replaces a field type of the same name with the later one', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();
    $fieldTypeRegistryService->register('zzCustom', FieldTypeDefinition::element('test::first'));
    $fieldTypeRegistryService->register('zzCustom', FieldTypeDefinition::element('test::second'));

    expect($fieldTypeRegistryService->all())->toHaveCount(1)
        ->and($fieldTypeRegistryService->get('zzCustom')?->target)->toBe('test::second')
        ->and($fieldTypeRegistryService->has('zzUnknown'))->toBeFalse();
});

it('hands the element of a field type what its resolver computes', function (): void {
    $definition = FieldTypeDefinition::element('test::custom-field', fn(array $field, array $record, int|string|null $modelId): array => [
        'value' => $record[$field['name']] ?? null,
        'modelId' => $modelId,
    ]);

    expect($definition->resolveProps(['name' => 'custom'], ['custom' => 'x'], 42))->toBe(['value' => 'x', 'modelId' => 42]);
});

it('replaces a picklist of the same name with the later one', function (): void {
    $picklistRegistryService = new PicklistRegistryService();
    $picklistRegistryService->register('zz-status', fn(): array => ['first']);
    $picklistRegistryService->register('zz-status', fn(): array => ['second']);

    expect(($picklistRegistryService->get('zz-status'))())->toBe(['second'])
        ->and($picklistRegistryService->has('zz-unknown'))->toBeFalse()
        ->and($picklistRegistryService->get('zz-unknown'))->toBeNull();
});
