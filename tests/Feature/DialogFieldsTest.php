<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Noerd\Resources\Definition\DialogFields;
use Noerd\Resources\Field;
use Noerd\Resources\Gateway\DialogInput;
use Noerd\Resources\ResourceContext;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * The checked input of a dialog with a choice of a picklist and one of its own options.
 */
function zzReasonInput(bool $allowOther, array $data): array
{
    app(PicklistRegistryService::class)->register('zzReasons', fn(): array => ['late' => 'Late']);
    writeScreenYaml('zzdialog::zz-reason-dialog', ['title' => 'Zz', 'fields' => [
        ['field' => 'reason', 'type' => 'select', 'allowOther' => $allowOther, 'options' => ['picklist' => 'zzReasons']],
        ['field' => 'tone', 'type' => 'select', 'allowOther' => $allowOther, 'options' => [['value' => 'kind', 'label' => 'Kind']]],
    ]], 'dialog');

    return app(DialogInput::class)->validated('zzdialog::zz-reason-dialog', new ResourceContext(1, ResourceContext::SCREEN), [], $data);
}

afterEach(fn() => File::deleteDirectory(appConfigsPath('zzdialog')));

it('reads the input of a dialog off the fields of its YAML', function (): void {
    $fields = collect(DialogFields::of([
        ['field' => 'decision', 'type' => 'select', 'required' => true, 'options' => [['value' => 'approve', 'label' => 'Approve'], ['value' => 'reject', 'label' => 'Reject']]],
        ['field' => 'comment', 'type' => 'textarea', 'description' => 'Why it was decided so.'],
        ['field' => 'notify', 'type' => 'checkbox'],
        ['field' => 'amount', 'type' => 'currency'],
        ['field' => 'due_on', 'type' => 'date'],
        ['field' => 'email', 'type' => 'email', 'helpText' => 'Where the answer goes.'],
        ['type' => 'block', 'fields' => [['field' => 'note', 'type' => 'text']]],
        ['field' => 'shown', 'type' => 'text', 'readOnly' => true],
        ['type' => 'spacer'],
    ]))->keyBy(fn(Field $field): string => $field->name);

    expect($fields->keys()->all())->toBe(['decision', 'comment', 'notify', 'amount', 'due_on', 'email', 'note'])
        ->and($fields['decision']->describe())->toMatchArray(['type' => 'enum', 'values' => ['approve', 'reject'], 'required' => true])
        ->and($fields['comment']->describe())->toMatchArray(['type' => 'string', 'description' => 'Why it was decided so.'])
        ->and($fields['notify']->describe()['type'])->toBe('boolean')
        ->and($fields['amount']->describe()['type'])->toBe('number')
        ->and($fields['due_on']->describe()['type'])->toBe('date')
        ->and($fields['email']->describe()['description'])->toBe('Where the answer goes.')
        ->and(validator(['email' => 'nobody'], $fields['email']->validationRules(true))->passes())->toBeFalse();
});

it('checks what a client sends by the fields of the dialog', function (): void {
    $rules = [];
    foreach (DialogFields::of([
        ['field' => 'decision', 'type' => 'select', 'required' => true, 'options' => [['value' => 'approve'], ['value' => 'reject']]],
        ['field' => 'count', 'type' => 'number'],
    ]) as $field) {
        $rules += $field->validationRules(true);
    }

    expect(validator(['decision' => 'approve', 'count' => 3], $rules)->passes())->toBeTrue()
        ->and(validator(['decision' => 'maybe'], $rules)->passes())->toBeFalse()
        ->and(validator(['count' => 'many'], $rules)->passes())->toBeFalse();
});

describe('a choice of a dialog', function (): void {
    it('takes an offered value alone', function (string $field): void {
        expect(zzReasonInput(false, ['reason' => 'late', 'tone' => 'kind']))->toBe(['reason' => 'late', 'tone' => 'kind'])
            ->and(fn() => zzReasonInput(false, [$field => 'other']))->toThrow(ValidationException::class);
    })->with(['of a picklist' => 'reason', 'of its options' => 'tone']);

    it('takes any value where others are allowed', function (): void {
        expect(zzReasonInput(true, ['reason' => 'other', 'tone' => 'other']))->toBe(['reason' => 'other', 'tone' => 'other']);
    });
});
