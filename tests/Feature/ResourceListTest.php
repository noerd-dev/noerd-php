<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Noerd\Contracts\CustomAttributeDefinitionsContract;
use Noerd\Dashboard\DashboardCard;
use Noerd\Data\CustomAttributeField;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Layout\ListFilter;
use Noerd\Lint\ResourceLayoutLinter;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceListResolver;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNote;
use Noerd\Tests\Support\UsesGatewayNotes;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesGatewayNotes::class);

class ZzOwnerListResource extends ModelResource
{
    protected string|false|null $listYaml = 'zzsupport::zz-owner-list';

    public static function model(): string
    {
        return NoerdTenant::class;
    }
}

function zzDenyReadingNotes(): void
{
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(?NoerdUser $user, string $modelClass): bool => $modelClass !== ZzGatewayNote::class);
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZGATE');
    $this->beta = ZzGatewayNote::create(['title' => 'Beta', 'email' => 'alpha@example.test', 'status' => 'open']);
    $this->alpha = ZzGatewayNote::create(['title' => 'Alpha', 'email' => 'first@example.test', 'status' => 'done']);
    $this->foreignNote();
    $this->titles = fn(array $input = [], ?ResourceContext $context = null): array => $this->gateway->list('zz_note', $context ?? ResourceContext::api(), ['sort' => 'title', ...$input])->pluck('title')->all();
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzsupport'));
});

it('sorts, filters and pages the records of the tenant', function (): void {
    expect(($this->titles)())->toBe(['Alpha', 'Beta'])
        ->and(($this->titles)(['direction' => 'desc']))->toBe(['Beta', 'Alpha'])
        ->and(($this->titles)(['filters' => ['status' => 'open']]))->toBe(['Beta'])
        ->and(($this->titles)(['per_page' => 1, 'page' => 2]))->toBe(['Beta'])
        ->and($this->gateway->list('zz_note', ResourceContext::api(), ['per_page' => 1])->total())->toBe(2);
});

it('refuses what the list does not offer, naming it', function (array $input, string $failing): void {
    expect(fn() => $this->gateway->list('zz_note', ResourceContext::api(), $input))->toThrow(function (ValidationException $exception) use ($failing): void {
        expect(array_keys($exception->errors()))->toBe([$failing]);
    });
})->with([
    'a column to sort by' => [['sort' => 'tenant_id'], 'sort'],
    'a value of a filter' => [['filters' => ['status' => 'lost']], 'filters.status'],
    'a page size' => [['per_page' => 5000], 'per_page'],
    'a view' => [['view' => 'nope'], 'view'],
    'a filter that does not exist' => [['filters' => ['nowhere' => 1]], 'filters.nowhere'],
    'a filter without a value' => [['filters' => ['nowhere' => null]], 'filters.nowhere'],
    'a filter beside the filters' => [['parent_id' => 1], 'parent_id'],
    'a column that does not exist' => [['column_filters' => ['nowhere' => 'x']], 'column_filters.nowhere'],
    'a hidden column' => [['column_filters' => ['tenant_id' => '1']], 'column_filters.tenant_id'],
    'a comparison without a value' => [['column_filters' => ['title' => '>=']], 'column_filters.title'],
]);

it('names what a program may filter by', function (): void {
    $list = fn(array $input) => fn() => $this->gateway->list('zz_note', ResourceContext::mcp(), $input);
    $this->writeNoteList(['title', 'email']);

    expect($list(['column_filters' => ['status' => 'open']]))->toThrow(ValidationException::class, 'Unknown name: column_filters.status. Allowed: title, email.')
        ->and($list(['column_filters' => ['nowhere' => 'open']]))->toThrow(ValidationException::class, 'Unknown name: column_filters.nowhere. Allowed: title, email.')
        ->and($this->gateway->schema('zz_note', ResourceContext::mcp())['column_filters'])->toBe(['title' => 'text', 'email' => 'text']);
});

describe('the search', function (): void {
    it('reads every text column while the list restricts nothing, and only what it names otherwise', function (): void {
        expect(($this->titles)(['search' => 'alpha']))->toBe(['Alpha', 'Beta'])
            ->and($this->gateway->listOf('zz_note', ResourceContext::api())->searchColumns)->toBe(['title', 'email', 'status']);

        $this->writeNoteList(config: ['searchableColumns' => ['title']]);

        expect(($this->titles)(['search' => 'alpha']))->toBe(['Alpha'])
            ->and(($this->titles)(['search' => 'alpha'], ResourceContext::mcp()))->toBe(['Alpha'])
            ->and(($this->titles)(['search' => 'alpha'], ResourceContext::screenList(['searchableColumns' => ['email'], 'columns' => [['field' => 'title']]])))->toBe(['Beta']);
    });

    it('matches every word in one of the columns, in any order', function (string $search, array $found): void {
        expect(($this->titles)(['search' => $search]))->toBe($found);
    })->with([
        'two words' => ['beta alpha', ['Beta']],
        'blanks around them' => ['  alpha   first ', ['Alpha']],
        'one without a match' => ['alpha gamma', []],
        'blanks alone' => ['   ', ['Alpha', 'Beta']],
    ]);

    it('reads only what the type stores', function (): void {
        $this->writeNoteList(config: ['searchableColumns' => ['email', 'no_such_column']]);

        expect($this->gateway->listOf('zz_note', ResourceContext::api())->searchColumns)->toBe(['email'])
            ->and(($this->titles)(['search' => 'alpha']))->toBe(['Beta']);
    });

    it('finds a key of custom_attributes whatever its case', function (): void {
        $this->registerNote(fields: ['custom_attributes.nickname' => ['type' => 'string', 'nullable' => true]]);
        $this->writeNoteList(config: ['searchableColumns' => ['custom_attributes.nickname']]);
        $this->alpha->update(['custom_attributes' => ['nickname' => 'Steffi']]);

        expect(($this->titles)(['search' => 'steff']))->toBe(['Alpha'])
            ->and(($this->titles)(['search' => 'STEFF']))->toBe(['Alpha']);
    });
});

describe('the rows', function (): void {
    it('hold the fields of the list on a headless channel and the whole read shape on a screen', function (): void {
        $this->writeNoteList(['title', 'email']);

        $rows = $this->gateway->listValues('zz_note', ResourceContext::api(), ['sort' => 'title'])['data'];
        $narrowed = $this->gateway->listValues('zz_note', ResourceContext::mcp(), ['sort' => 'title'], ['title'])['data'];
        $screen = $this->gateway->rows('zz_note', ResourceContext::screenList(['columns' => [['field' => 'title']]]), ['sort' => 'title'])->items();

        expect(array_keys($rows[0]))->toBe(['id', 'title', 'email'])
            ->and(array_keys($narrowed[0]))->toBe(['id', 'title'])
            ->and($screen[0])->toHaveKeys(['id', 'title', 'email', 'status', 'version']);
    });

    it('are exported all, with the columns the type declares', function (): void {
        $export = $this->gateway->export('zz_note', ResourceContext::screen(), ['sort' => 'title'], [['field' => 'title'], ['field' => 'zz_unknown'], ['field' => 'email']]);

        expect(array_column($export->columns, 'field'))->toBe(['title', 'email'])
            ->and(array_column([...$export->rows()], 'title'))->toBe(['Alpha', 'Beta']);
    });

    it('are counted for a dashboard card, by its filters, for a person who may list them', function (): void {
        $value = fn(array $filters = []): ?string => DashboardCard::make('Notes')->count('zz_note', $filters)->toArray()['value'];

        expect($value())->toBe('2')
            ->and($value(['status' => 'open']))->toBe('1');

        zzDenyReadingNotes();

        expect($value())->toBeNull();
    });

    it('are the options of a list filter, none to a person who may not list them', function (): void {
        $options = fn(): array => ListFilter::fromArray(['label' => 'Note', 'field' => 'parent_id', 'type' => 'resource', 'resource' => 'zz_note'])->resolvedOptions();

        expect($options())->toEqual([$this->beta->id => 'Beta', $this->alpha->id => 'Alpha']);

        zzDenyReadingNotes();

        expect($options())->toBe([]);
    });
});

describe('a view', function (): void {
    beforeEach(function (): void {
        $this->writeNoteList(['title'], ['searchableColumns' => ['title']]);
        $this->writeNoteList(['email', 'title'], ['title' => 'Mails', 'searchableColumns' => ['email']], 'mails');
    });

    it('is described next to the list to a machine client', function (): void {
        $views = [
            'default' => ['title' => 'Notes', 'search' => ['title'], 'columns' => ['title']],
            'mails' => ['title' => 'Mails', 'search' => ['email'], 'columns' => ['email', 'title']],
        ];

        expect($this->gateway->listViews('zz_note', ResourceContext::mcp()))->toBe($views)
            ->and($this->gateway->schema('zz_note', ResourceContext::api()))->toMatchArray(['search' => ['title'], 'views' => $views]);
    });

    it('brings its own search, columns and column filters', function (): void {
        expect(($this->titles)(['search' => 'alpha']))->toBe(['Alpha'])
            ->and(($this->titles)(['search' => 'alpha', 'view' => 'mails']))->toBe(['Beta'])
            ->and(array_keys($this->gateway->listValues('zz_note', ResourceContext::api(), ['view' => 'mails'])['data'][0]))->toBe(['id', 'email', 'title'])
            ->and(($this->titles)(['view' => 'mails', 'column_filters' => ['email' => 'first@example.test']]))->toBe(['Alpha']);
    });
});

describe('a column filter', function (): void {
    it('narrows by the expression of a stored field, a screen ignores any other', function (): void {
        $context = ResourceContext::screenList(['columns' => [['field' => 'title']]]);

        expect(array_column($this->gateway->rows('zz_note', $context, ['column_filters' => ['title' => 'Alp', 'secret' => 'x']])->items(), 'title'))->toBe(['Alpha']);
    });

    it('finds the records without a value when it excludes one', function (): void {
        ZzGatewayNote::create(['title' => 'Gamma', 'status' => null]);
        $this->writeNoteList(['title', 'status']);

        expect(($this->titles)(['column_filters' => ['status' => '!=open']]))->toBe(['Alpha', 'Gamma']);
    });

    it('is of the type of the custom attribute the tenant defined', function (): void {
        app()->instance(CustomAttributeDefinitionsContract::class, new class (TenantHelper::requireTenantId()) implements CustomAttributeDefinitionsContract {
            public function __construct(private readonly int $tenantId) {}

            public function fieldsFor(string $modelClass): array
            {
                return $modelClass !== ZzGatewayNote::class || TenantHelper::requireTenantId() !== $this->tenantId ? [] : [
                    new CustomAttributeField('priority', 'Priority', 'select', options: ['low' => 'Low', 'high' => 'High']),
                    new CustomAttributeField('urgent', 'Urgent', 'checkbox'),
                    new CustomAttributeField('hours', 'Hours', 'number'),
                    new CustomAttributeField('budget', 'Budget', 'currency'),
                    new CustomAttributeField('due', 'Due', 'date'),
                    new CustomAttributeField('remark', 'Remark', 'text'),
                ];
            }
        });

        expect($this->gateway->columnFilterTypes('zz_note', $this->noteContext()))->toMatchArray([
            'title' => 'text',
            'custom_attributes.priority' => 'badge',
            'custom_attributes.urgent' => 'bool',
            'custom_attributes.hours' => 'number',
            'custom_attributes.budget' => 'number',
            'custom_attributes.due' => 'date',
            'custom_attributes.remark' => 'text',
        ]);

        $otherTenant = new ResourceContext(NoerdTenant::factory()->create()->id, ResourceContext::API, layout: $this->noteForm());

        expect($this->gateway->columnFilterTypes('zz_note', $otherTenant))->toHaveKey('title')->not->toHaveKey('custom_attributes.priority');
    });
});

describe('a date or year filter', function (): void {
    beforeEach(function (): void {
        $this->travelTo('2026-06-15');
        $this->registerNote(fields: ['created_at' => ['type' => 'datetime', 'readOnly' => true, 'filterable' => true]]);
        ZzGatewayNote::query()->where('title', 'Alpha')->update(['created_at' => '2026-06-10 09:30:00']);
        ZzGatewayNote::query()->where('title', 'Beta')->update(['created_at' => '2025-03-01 18:00:00']);
        $this->filter = fn(string $type): mixed => $this->writeNoteList(config: ['filters' => [['field' => 'created_at', 'label' => 'Created', 'type' => $type]]]);
    });

    it('narrows a timestamp to its period on every channel', function (string $type, string $value, array $expected): void {
        ($this->filter)($type);
        $input = ['filters' => ['created_at' => $value]];

        expect(($this->titles)($input, ResourceContext::screen()))->toBe($expected)
            ->and(($this->titles)($input, ResourceContext::api()))->toBe($expected)
            ->and(($this->titles)($input, ResourceContext::mcp()))->toBe($expected);
    })->with([
        'from a day' => ['dateFrom', '2026-01-01', ['Alpha']],
        'from a period' => ['dateFrom', 'this_month', ['Alpha']],
        'until a day' => ['dateUntil', '2025-03-01', ['Beta']],
        'a year' => ['years', '2025', ['Beta']],
    ]);

    it('refuses what is neither a day nor a period', function (): void {
        ($this->filter)('dateFrom');

        ($this->titles)(['filters' => ['created_at' => 'next_century']]);
    })->throws(ValidationException::class);
});

describe('the YAML of the list', function (): void {
    it('is the one of the owning app, whatever app is selected', function (): void {
        $this->writeNoteList(config: ['searchableColumns' => ['title']]);
        $this->writeNoteList(config: ['searchableColumns' => ['email']], app: 'zzgateapp');
        TenantHelper::setSelectedApp('ZZGATEAPP');

        expect(($this->titles)(['search' => 'alpha']))->toBe(['Alpha'])
            ->and(($this->titles)(['search' => 'alpha'], ResourceContext::screen()))->toBe(['Alpha']);
    });

    it('is found in a folder no tenant app is named after', function (): void {
        writeScreenYaml('zzsupport::zz-owner-list', ['title' => 'Owner list', 'columns' => [['field' => 'name']]]);
        app(ResourceRegistry::class)->register(ZzOwnerListResource::class, 'zz_owner_list', ['plural' => 'zz_owner_lists', 'label' => 'entry']);

        expect(app(ResourceListResolver::class)->config(app(ResourceRegistry::class)->get('zz_owner_list'), ResourceContext::screen()))
            ->toMatchArray(['title' => 'Owner list', 'columns' => [['field' => 'name']]]);
    });

    it('is reported by noerd:lint where it searches what the type does not declare', function (): void {
        $this->writeNoteList(config: ['searchableColumns' => ['title', 'no_such_field']]);

        $issues = app(ResourceLayoutLinter::class)->lint();

        expect($issues)->toHaveCount(1)
            ->and($issues[0])->toMatchArray(['location' => 'searchableColumns.no_such_field', 'severity' => 'error', 'file' => appConfigsPath('zzgateway/lists/zz-gateway-notes-list.yml')]);
    });
});
