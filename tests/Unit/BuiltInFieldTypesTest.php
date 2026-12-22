<?php

declare(strict_types=1);

use Noerd\Helpers\BuiltInFieldTypes;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->fieldTypeRegistryService = new FieldTypeRegistryService();
    BuiltInFieldTypes::register($this->fieldTypeRegistryService);
});

it('names an element of the core for a shipped field type', function (string $type): void {
    expect($this->fieldTypeRegistryService->get($type)?->target)->toMatch('/^noerd::[a-z-]+$/');
})->with([
    'picklist', 'setupCollectionSelect', 'belongsToMany', 'checkbox', 'richText', 'translatableRichText', 'translatableText', 'translatableTextarea', 'currency',
    'textarea', 'file', 'spacer', 'phone', 'email', 'select', 'image', 'mediaFile', 'pickMany',
]);

it('hands a plain element nothing besides the value of its field', function (): void {
    expect($this->fieldTypeRegistryService->get('checkbox')?->resolveProps(['field' => 'flag', 'type' => 'checkbox']))->toBe([]);
});
