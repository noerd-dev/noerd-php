<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Noerd\Helpers\SetupFieldTypeConverter;
use Noerd\Layout\FieldRules;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Services\SetupCollectionService;
use Noerd\Services\TenantContextService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $data
 */
function zzCollectionEntry(NoerdTenant $tenant, array $data, int $sort = 0): NoerdCollectionEntry
{
    return inTenant($tenant, fn(): NoerdCollectionEntry => NoerdCollectionEntry::create([
        'collection_id' => NoerdCollection::firstOrCreate(['collection_key' => 'ZZ-EXAMPLE'], ['name' => 'Zz'])->id,
        'data' => $data,
        'sort_order' => $sort,
    ]));
}

function zzAsText(mixed $value): mixed
{
    return SetupFieldTypeConverter::convertCollectionData(['code' => $value], 'zz-example')['code'];
}

function zzAsTranslation(mixed $value): mixed
{
    return SetupFieldTypeConverter::convertCollectionData(['name' => $value], 'zz-example')['name'];
}

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create();
    $this->definitionPath = appConfigsPath('setup/collections/zz-example.yml');
    File::put($this->definitionPath, <<<'YAML'
        key: ZZ-EXAMPLE
        title: Zz Example
        fields:
          - field: name
            type: translatableText
          - field: code
            type: text
        YAML);
});

afterEach(fn() => File::delete($this->definitionPath));

it('reads the fields of a collection from the app configs', function (): void {
    expect(SetupCollectionService::getCollectionFields('zz-example')['fields'])->toBe([
        ['field' => 'name', 'type' => 'translatableText'],
        ['field' => 'code', 'type' => 'text'],
    ])
        ->and(SetupCollectionService::getCollectionFields('zz-none'))->toBeNull()
        ->and(SetupCollectionService::getCollectionFields(null))->toBeNull();
});

describe('select options', function (): void {
    beforeEach(function (): void {
        zzCollectionEntry($this->tenant, ['name' => ['en' => 'France'], 'code' => 'FR'], 2);
        $this->germany = zzCollectionEntry($this->tenant, ['name' => ['de' => 'Deutschland', 'en' => 'Germany'], 'code' => 'DE'], 1);
    });

    it('labels the entries in the chosen language, else in the default one', function (): void {
        session([NoerdLanguage::SESSION_KEY => 'de']);

        expect(inTenant($this->tenant, fn(): array => SetupCollectionService::selectOptions('ZZ-EXAMPLE', 'name', 'code')))->toBe([
            ['value' => 'DE', 'label' => 'Deutschland'],
            ['value' => 'FR', 'label' => 'France'],
        ]);
    });

    it('takes the id of an entry as its value without a value field', function (): void {
        expect(inTenant($this->tenant, fn(): array => SetupCollectionService::selectOptions('ZZ-EXAMPLE'))[0])
            ->toBe(['value' => $this->germany->id, 'label' => 'Germany']);
    });

    it('offers a new entry in the same request', function (): void {
        $codes = fn(): array => array_column(inTenant($this->tenant, fn(): array => SetupCollectionService::selectOptions('ZZ-EXAMPLE', 'name', 'code')), 'value');
        expect($codes())->toBe(['DE', 'FR']);

        zzCollectionEntry($this->tenant, ['name' => ['en' => 'Austria'], 'code' => 'AT']);

        expect($codes())->toBe(['AT', 'DE', 'FR']);
    });

    it('offers nothing for a collection the tenant does not have', function (): void {
        expect(inTenant(NoerdTenant::factory()->create(), fn(): array => SetupCollectionService::selectOptions('ZZ-EXAMPLE')))->toBe([]);
    });

    it('takes only an entry of the collection as a value, any value while it has none', function (): void {
        $accepts = fn(string $collection, string $value): bool => inTenant($this->tenant, fn(): bool => validator(['country' => $value], ['country' => FieldRules::for([
            'field' => 'country',
            'type' => 'setupCollectionSelect',
            'options' => ['collection' => $collection, 'label' => 'name', 'value' => 'code'],
        ])])->passes());

        expect($accepts('ZZ-EXAMPLE', 'DE'))->toBeTrue()
            ->and($accepts('ZZ-EXAMPLE', 'XX'))->toBeFalse()
            ->and($accepts('ZZ-NONE', 'XX'))->toBeTrue();
    });
});

describe('values and the type of their field', function (): void {
    it('stores an entry in the types its collection names', function (): void {
        $entry = zzCollectionEntry($this->tenant, ['name' => 'Red', 'code' => ['en' => 'R'], 'other' => ['kept']]);

        expect($entry->fresh()->data)->toEqual(['name' => ['en' => 'Red'], 'code' => 'R', 'other' => ['kept']]);
    });

    it('leaves the values of a collection without a definition alone', function (): void {
        expect(SetupFieldTypeConverter::convertCollectionData(['name' => 'Red'], 'zz-none'))->toBe(['name' => 'Red']);
    });

    it('gives every active language the plain text', function (): void {
        addTenantLanguage($this->tenant->id, 'de');
        addTenantLanguage($this->tenant->id, 'fr')->update(['is_active' => false]);

        expect(inTenant($this->tenant, fn(): mixed => zzAsTranslation('Red')))->toBe(['en' => 'Red', 'de' => 'Red']);
    });

    it('keeps a translation, also into a language switched off', function (): void {
        addTenantLanguage($this->tenant->id, 'pt')->update(['is_active' => false]);

        expect(inTenant($this->tenant, fn(): mixed => zzAsTranslation(['pt' => 'Vermelho'])))->toBe(['pt' => 'Vermelho']);
    });

    it('starts a translation with empty texts where the value is no text', function (array $value): void {
        expect(inTenant($this->tenant, fn(): mixed => zzAsTranslation($value)))->toBe(['en' => '']);
    })->with([
        'a list' => [['a', 'b']],
        'a map' => [['min' => 1, 'max' => 5]],
    ]);

    it('takes the text of the default language, else the first one that is filled', function (array $value, string $text): void {
        expect(inTenant($this->tenant, fn(): mixed => zzAsText($value)))->toBe($text);
    })->with([
        'default language' => [['de' => 'Rot', 'en' => 'Red'], 'Red'],
        'default language missing' => [['fr' => 'Rouge'], 'Rouge'],
        'default language empty' => [['en' => '', 'fr' => null, 'de' => 'Rot'], 'Rot'],
        'nothing filled' => [['en' => '', 'de' => null], ''],
    ]);

    it('keeps a value that is no translation', function (mixed $value): void {
        expect(inTenant($this->tenant, fn(): mixed => zzAsText($value)))->toBe($value);
    })->with([
        'a text' => 'plain',
        'a list' => [['a', 'b']],
        'rows' => [[['title' => 'Row']]],
        'a language with a structured value' => [['de' => ['nested']]],
        'a map with keys like language codes' => [['min' => 1, 'max' => 5]],
        'a language the tenant cannot have' => [['pt' => 'Vermelho']],
    ]);

    it('knows the languages of the supported locales without a tenant', function (): void {
        TenantContextService::system(function (): void {
            expect(zzAsText(['pt' => 'Vermelho']))->toBe('Vermelho')
                ->and(zzAsText(['de-DE' => 'Rot']))->toBe('Rot')
                ->and(zzAsText(['min' => 1, 'max' => 5]))->toBe(['min' => 1, 'max' => 5]);
        });
    });
});
