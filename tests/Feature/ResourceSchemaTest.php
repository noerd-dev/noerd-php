<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Noerd\Lint\ResourceLayoutLinter;
use Noerd\Resources\Field;
use Noerd\Resources\ResourceExtension;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNote;
use Noerd\Tests\Support\UsesGatewayNotes;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesGatewayNotes::class);

class ZzGatewaySettingsExtension extends ResourceExtension
{
    public function fields(): array
    {
        return [Field::map('settings')->nullable()];
    }
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZGATE');
});

describe('the description of a type', function (): void {
    it('names its operations and its fields with the rules of the form', function (): void {
        $schema = $this->gateway->schema('zz_note', $this->noteContext($this->noteForm(['email' => ['required' => true]])));
        $fields = collect($schema['fields'])->keyBy('name');

        expect($schema['type'])->toBe('zz_note')
            ->and($schema['operations'])->toBe(['list', 'get', 'create', 'update', 'delete'])
            ->and($fields['email'])->toMatchArray(['required' => true, 'label' => 'Email'])
            ->and($fields['created_at']['read_only'])->toBeTrue()
            ->and($fields['parent_id']['reference'])->toBe('zz_note')
            ->and($fields['status'])->toMatchArray(['values' => ['open', 'done'], 'reactive' => true])
            ->and($fields['title'])->not->toHaveKey('reactive');
    });

    it('names no operation the person may not run', function (): void {
        allowOnlyReading();

        expect($this->gateway->schema('zz_note', $this->noteContext())['operations'])->toBe(['list', 'get']);
    });
});

describe('the writable fields', function (): void {
    beforeEach(function (): void {
        $this->writable = fn(array $fields, bool $creating = true): array => array_map(
            fn(Field $field): string => $field->name,
            $this->gateway->writableFields('zz_note', $this->noteContext(['fields' => $fields]), $creating),
        );
    });

    it('leave out what the form shows read-only', function (bool $creating): void {
        $fields = [
            ['field' => 'title', 'type' => 'text'],
            ['field' => 'email', 'type' => 'email', 'readOnly' => true],
            ['field' => 'custom_attributes.size', 'type' => 'text', 'readOnly' => true],
            ['field' => 'custom_attributes.shelf', 'type' => 'text'],
        ];

        expect(($this->writable)($fields, $creating))->toBe(['title', 'custom_attributes.shelf'])
            ->and(array_map(fn(Field $field): string => $field->name, $this->gateway->inputFields('zz_note', $this->noteContext(['fields' => $fields]))))->toContain('email', 'custom_attributes.size');
    })->with(['on create' => [true], 'on update' => [false]]);

    it('hold a JSON column until the form locks the last key it shows', function (bool $locked, array $writable): void {
        app(ResourceRegistry::class)->extend('zz_note', ZzGatewaySettingsExtension::class);

        expect(($this->writable)([
            ['field' => 'settings.size', 'type' => 'text', 'readOnly' => true],
            ['field' => 'settings.colour', 'type' => 'text', 'readOnly' => $locked],
        ]))->toBe($writable);
    })->with([
        'one key open' => [false, ['settings']],
        'every key locked' => [true, []],
    ]);
});

describe('the options of a field', function (): void {
    it('are the values of an enum and the records of a reference in the tenant', function (): void {
        $own = ZzGatewayNote::create(['title' => 'Own']);
        $this->foreignNote();

        expect(array_column($this->gateway->options('zz_note', $this->noteContext(), 'status'), 'value'))->toBe(['open', 'done'])
            ->and($this->gateway->options('zz_note', $this->noteContext(), 'parent_id'))->toBe([['value' => $own->id, 'label' => 'Own']])
            ->and(fn() => $this->gateway->options('zz_note', $this->noteContext(), 'tenant_id'))->toThrow(InvalidArgumentException::class);
    });

    it('are the choices the form names: a picklist, searched, and inline options', function (): void {
        app(PicklistRegistryService::class)->register('zzColors', fn(?string $search = null): array => array_filter(['red' => 'Red', 'blue' => 'Blue'], fn(string $label): bool => $search === null || str_contains($label, $search)));
        $context = $this->noteContext($this->noteForm([
            'email' => ['type' => 'select', 'options' => ['picklist' => 'zzColors']],
            'title' => ['type' => 'select', 'options' => ['a', ['value' => 'b', 'label' => 'B']]],
        ]));
        $fields = collect($this->gateway->schema('zz_note', $context)['fields'])->keyBy('name');

        expect($this->gateway->options('zz_note', $context, 'email', 'Bl'))->toBe([['value' => 'blue', 'label' => 'Blue']])
            ->and($this->gateway->options('zz_note', $context, 'title'))->toBe([['value' => 'a', 'label' => 'a'], ['value' => 'b', 'label' => 'B']])
            ->and($fields['email']['has_options'])->toBeTrue()
            ->and($fields['title']['values'])->toBe(['a', 'b'])
            ->and($this->gateway->hasOptions('zz_note', $context))->toBeTrue();
    });

    it('are the picklist its declaration names, which its values must stand in', function (): void {
        app(PicklistRegistryService::class)->register('zzNoteColours', fn(): array => [['value' => 'red', 'label' => 'Red']]);
        $this->registerNote(fields: ['status' => ['type' => 'string', 'nullable' => true, 'options' => 'zzNoteColours']]);
        $note = ZzGatewayNote::create(['title' => 'T', 'status' => 'gone']);

        expect($this->gateway->options('zz_note', $this->noteContext(), 'status'))->toBe([['value' => 'red', 'label' => 'Red']])
            ->and(fn() => $this->gateway->create('zz_note', $this->noteContext(), ['title' => 'T', 'status' => 'blue']))->toThrow(ValidationException::class)
            ->and($this->gateway->create('zz_note', $this->noteContext(), ['title' => 'T', 'status' => 'red'])->status)->toBe('red')
            ->and($this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'U', 'status' => 'gone'])->title)->toBe('U');
    });
});

it('reports with noerd:lint a form field the type does not declare', function (): void {
    $this->writeNoteDetail([['field' => 'title', 'type' => 'text'], ['field' => 'secret_column', 'type' => 'text']]);

    $issues = collect(app(ResourceLayoutLinter::class)->lint())->pluck('message', 'location');

    expect($issues->keys()->all())->toBe(['fields[secret_column]'])
        ->and($issues->first())->toContain('declares no field [secret_column]');
});
