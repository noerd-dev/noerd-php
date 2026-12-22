<?php

declare(strict_types=1);

use Noerd\Layout\FieldNames;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('names the value of the record a field holds, and none for a field that holds nothing', function (): void {
    expect(FieldNames::of(['field' => 'defaultInvoiceAddress.locality', 'type' => 'text']))->toBe('defaultInvoiceAddress.locality')
        ->and(FieldNames::of(['field' => 'document', 'type' => 'file']))->toBe('document')
        ->and(FieldNames::of(['type' => 'spacer']))->toBeNull()
        ->and(FieldNames::of(['type' => 'block', 'fields' => []]))->toBeNull()
        ->and(FieldNames::of(['type' => 'text']))->toBeNull();
});
