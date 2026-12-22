<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Helpers\QuickMenuConfig;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Lint\ConfigLinter;
use Noerd\Models\NoerdTenant;
use Noerd\Presenters\LinkResolver;
use Noerd\Resources\Definition\InvalidScreenConfigException;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\Operation;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

/**
 * @return list<string>
 */
function zzOperationsOn(string $channel): array
{
    $resource = app(ResourceRegistry::class)->get('zz_screen_item');

    return array_values(array_map(
        fn(Operation $operation): string => $operation->value,
        array_filter(Operation::cases(), fn(Operation $operation): bool => $resource->offersOn($operation, test()->itemContext($channel))),
    ));
}

/**
 * @return list<string>
 */
function zzStepsOn(string $channel): array
{
    return array_map(fn(ResourceAction $action): string => $action->name, app(ResourceGateway::class)->actions('zz_screen_item', test()->itemContext($channel)));
}

/**
 * The issues of the item's screens, narrowed by a part of their location or message.
 *
 * @return Collection<int, array<string, mixed>>
 */
function zzChannelIssues(string $part): Collection
{
    return collect(app(ConfigLinter::class)->lint([appConfigsPath()]))
        ->filter(fn(array $issue): bool => str_contains($issue['file'], 'zzscreen') && (str_contains($issue['location'], $part) || str_contains($issue['message'], $part)))
        ->values();
}

beforeEach(function (): void {
    $this->tenantId = actingAsNoerdUserForApp('ZZSCREEN')->selected_tenant_id;
    $this->routeItems();
    $this->writeItemList();
    $this->writeItemDetail();
    $this->writeItemDialog('archive_zz_item', [['field' => 'reason', 'type' => 'text']], ['channels' => ['screen', 'mcp', 'agent']]);
    $this->item = $this->screenItem();
    $this->gateway = app(ResourceGateway::class);
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzother'));
});

it('opens nothing for a file that names no channel, not even the screen', function (string $channels): void {
    File::put(appConfigsPath('zzscreen/lists/zz-screen-items-list.yml'), "title: Zz\naccess: members\n{$channels}columns:\n  - field: title\n");
    File::put(appConfigsPath('zzscreen/details/zz-screen-item-detail.yml'), "title: Zz\naccess: members\n{$channels}fields:\n  - field: title\n    type: text\n");
    app(ResourceDirectory::class)->forget();
    StaticConfigHelper::flushRuntimeCaches();

    $this->get(route('zz.items.index'))->assertNotFound();
    $this->get(route('zz.items.edit', ['modelId' => $this->item->id]))->assertNotFound();

    expect(zzOperationsOn(ResourceContext::API))->toBe([])
        ->and(zzOperationsOn(ResourceContext::MCP))->toBe([])
        ->and(zzOperationsOn(ResourceContext::AGENT))->toBe([]);
})->with([
    'no key' => [''],
    'no entry' => ["channels:\n"],
    'every entry commented out' => ["channels:\n  #- screen\n"],
]);

it('refuses an unknown channel, naming it', function (): void {
    $this->writeItemList(['channels' => ['web']]);

    StaticConfigHelper::opensOn('list', 'zzscreen::zz-screen-items-list', ResourceContext::SCREEN);
})->throws(InvalidScreenConfigException::class, 'web');

describe('a list that leaves out the screen', function (): void {
    beforeEach(fn() => $this->writeItemList(['channels' => ['mcp']]));

    it('is no page, no picker and no bulk action', function (): void {
        $this->get(route('zz.items.index'))->assertNotFound();
        $this->get(route('zz.items.index', ['select' => 1]))->assertNotFound();
        $this->post(route('zz.items.bulk', ['action' => 'delete_selected']), ['ids' => [$this->item->id]])->assertNotFound();
    });

    it('is linked by nothing', function (): void {
        expect(app(LinkResolver::class)->url('zz.items.index'))->toBeNull();
    });

    it('keeps the form of the record', function (): void {
        $this->get(route('zz.items.edit', ['modelId' => $this->item->id]))->assertOk();
    });
});

describe('a view of a list', function (): void {
    it('is missing in the switcher while it leaves out the screen', function (): void {
        $this->writeItemList(['channels' => ['mcp']], 'cards');
        $this->writeItemList(view: 'slim');

        expect(json_encode($this->get(route('zz.items.index'))->assertOk()->inertiaProps('list')))->toContain('slim')->not->toContain('cards')
            ->and(array_keys(StaticConfigHelper::getListViews('zzscreen::zz-screen-items-list')))->toContain('slim')->not->toContain('cards');
    });

    it('is found while another app is selected, as in a tile of a foreign form', function (): void {
        $this->writeItemList(view: 'slim');
        NoerdTenant::query()->findOrFail($this->tenantId)->assignApp(ensureTenantApp('ZZOTHER'));
        TenantHelper::setSelectedApp('ZZOTHER');

        $views = $this->get(route('zz.items.index', ['view' => 'slim']))->assertOk()->inertiaProps('list.header.views');

        expect(array_column(array_filter($views, fn(array $view): bool => $view['active']), 'key'))->toBe(['slim']);
    });

    it('opens the page while only the list itself leaves out the screen', function (): void {
        $this->writeItemList(['channels' => ['mcp']]);
        $this->writeItemList(['channels' => ['screen']], 'slim');

        $this->get(route('zz.items.index'))->assertOk();
    });
});

describe('a detail that leaves out the screen', function (): void {
    beforeEach(fn() => $this->writeItemDetail(['channels' => ['mcp']]));

    it('is no page and takes no write', function (): void {
        $record = ['modelId' => $this->item->id];

        $this->get(route('zz.items.create'))->assertNotFound();
        $this->get(route('zz.items.edit', $record))->assertNotFound();
        $this->get(route('zz.items.show', $record))->assertNotFound();
        $this->post(route('zz.items.store'), ['record' => ['title' => 'New']])->assertNotFound();
        $this->put(route('zz.items.update', $record), ['record' => ['title' => 'Changed']])->assertNotFound();
        $this->delete(route('zz.items.destroy', $record))->assertNotFound();

        expect(ZzScreenItem::query()->pluck('title')->all())->toBe(['First']);
    });

    it('leaves the rows of the list without a link and the list without "New"', function (): void {
        $this->writeItemList(['actions' => [['label' => 'New', 'route' => 'zz.items.create']]]);

        $list = $this->get(route('zz.items.index'))->assertOk()->inertiaProps('list');

        expect($list['rows'])->toHaveCount(1)
            ->and($list['rows'][0]['link'] ?? null)->toBeNull()
            ->and(json_encode($list['header']))->not->toContain('zz-items\\/create');
    });

    it('is not replaced by the detail of another app', function (): void {
        NoerdTenant::query()->findOrFail($this->tenantId)->assignApp(ensureTenantApp('ZZOTHER'));
        writeScreenYaml('zzother::zz-screen-item-detail', ['fields' => [['field' => 'title', 'type' => 'text']]], 'detail');
        StaticConfigHelper::flushRuntimeCaches();

        $this->get(route('zz.items.edit', ['modelId' => $this->item->id]))->assertNotFound();
    });
});

describe('a headless channel', function (): void {
    it('lists where the list names it and reads and writes where the detail does', function (array $list, array $detail, array $offered): void {
        $this->writeItemList(['channels' => $list]);
        $this->writeItemDetail(['channels' => $detail]);

        expect(zzOperationsOn(ResourceContext::MCP))->toBe($offered);
    })->with([
        'list closed' => [['screen'], ['mcp'], ['get', 'create', 'update']],
        'detail closed' => [['mcp'], ['screen'], ['list']],
        'both closed' => [['screen'], ['screen', 'api'], []],
    ]);

    it('follows from no other channel', function (): void {
        $this->writeItemList(['channels' => ['screen', 'mcp']]);
        $this->writeItemDetail(['channels' => ['screen', 'mcp']]);

        expect(zzOperationsOn(ResourceContext::MCP))->toBe(['list', 'get', 'create', 'update'])
            ->and(zzOperationsOn(ResourceContext::API))->toBe([])
            ->and(zzOperationsOn(ResourceContext::AGENT))->toBe([]);
    });

    it('refuses the call of a closed detail and answers its write with the id alone', function (): void {
        $this->writeItemDetail(['channels' => ['screen']]);

        expect(fn() => $this->gateway->get('zz_screen_item', $this->itemContext(), $this->item->id))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->update('zz_screen_item', $this->itemContext(), $this->item->id, ['title' => 'Changed']))->toThrow(AuthorizationException::class)
            ->and($this->gateway->list('zz_screen_item', $this->itemContext())->items())->toHaveCount(1)
            ->and($this->gateway->written('zz_screen_item', $this->itemContext(), $this->item))->toBe(['id' => $this->item->id])
            ->and($this->gateway->written('zz_screen_item', $this->itemContext(ResourceContext::SCREEN), $this->item))->toHaveKey('title');
    });
});

describe('a dialog', function (): void {
    beforeEach(fn() => $this->writeItemDetail(['actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item'], ['label' => 'Greet', 'dialog' => 'greet_zz_item']]]));

    it('runs where its YAML is open, never on the REST API', function (): void {
        $this->writeItemDialog('archive_zz_item', [['field' => 'reason', 'type' => 'text']], ['channels' => ['screen', 'api', 'mcp']]);
        $this->writeItemDialog('greet_zz_item', [], ['channels' => ['screen']]);

        expect(zzStepsOn(ResourceContext::SCREEN))->toBe(['archive_zz_item', 'greet_zz_item'])
            ->and(zzStepsOn(ResourceContext::MCP))->toBe(['archive_zz_item'])
            ->and(zzStepsOn(ResourceContext::AGENT))->toBe([])
            ->and(zzStepsOn(ResourceContext::API))->toBe([]);
    });

    it('has no page while its YAML leaves out the screen', function (): void {
        $this->writeItemDialog('archive_zz_item', [['field' => 'reason', 'type' => 'text']], ['channels' => ['mcp']]);

        $this->get(route('zz.items.dialog', ['modelId' => $this->item->id, 'dialog' => 'archive_zz_item']))->assertNotFound();
    });

    it('requires on every channel what its YAML requires, unless a condition hides the field', function (string $channel): void {
        $this->writeItemDialog('archive_zz_item', [
            ['field' => 'reason', 'type' => 'text', 'required' => true, 'showIfNot' => 'silent'],
            ['field' => 'silent', 'type' => 'checkbox'],
        ]);
        $archive = fn(array $data): mixed => $this->gateway->act('zz_screen_item', 'archive_zz_item', $this->itemContext($channel), $this->item->id, $data);

        expect(fn() => $archive([]))->toThrow(ValidationException::class)
            ->and(fn() => $archive(['reason' => '']))->toThrow(ValidationException::class)
            ->and(fn() => $archive(['reason' => null]))->toThrow(ValidationException::class);

        $archive(['silent' => true, 'reason' => '']);

        expect($this->item->refresh()->status)->toBe('archived');
    })->with([ResourceContext::SCREEN, ResourceContext::MCP]);

    it('takes the start value of a required field that is left out, never for an emptied or an optional one', function (): void {
        $this->writeItemDialog('greet_zz_item', [['field' => 'name', 'type' => 'text', 'required' => true, 'default' => 'Ada']]);
        $this->writeItemDialog('archive_zz_item', [['field' => 'reason', 'type' => 'text', 'default' => 'outdated']]);
        $run = fn(string $dialog, array $data): mixed => $this->gateway->act('zz_screen_item', $dialog, $this->itemContext(), $this->item->id, $data);

        expect($run('greet_zz_item', [])->message)->toBe('Hello Ada.')
            ->and($run('greet_zz_item', ['name' => 'Bob'])->message)->toBe('Hello Bob.')
            ->and(fn() => $run('greet_zz_item', ['name' => '']))->toThrow(ValidationException::class);

        $run('archive_zz_item', []);

        expect($this->item->refresh()->status)->toBe('archived');
    });
});

describe('the channels of one entry', function (): void {
    it('keep a step from a channel the file opens', function (): void {
        $this->writeItemDetail(['actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item', 'channels' => ['screen', 'mcp']]]]);

        expect(zzStepsOn(ResourceContext::MCP))->toBe(['archive_zz_item'])
            ->and(zzStepsOn(ResourceContext::SCREEN))->toBe(['archive_zz_item'])
            ->and(zzStepsOn(ResourceContext::AGENT))->toBe([])
            ->and(fn() => $this->gateway->act('zz_screen_item', 'archive_zz_item', $this->itemContext(ResourceContext::AGENT), $this->item->id, []))->toThrow(StepNotOfferedException::class);
    });

    it('never open a channel the file leaves out', function (): void {
        $this->writeItemList(['channels' => ['screen']]);
        $this->writeItemDetail(['channels' => ['screen'], 'actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item', 'channels' => ['screen', 'agent']]]]);

        expect(zzStepsOn(ResourceContext::AGENT))->toBe([]);
    });

    it('keep a button off the screen that only machine clients run', function (): void {
        $this->writeItemDetail(['actions' => [
            ['label' => 'Machines', 'dialog' => 'archive_zz_item', 'channels' => ['mcp']],
            ['label' => 'People', 'dialog' => 'archive_zz_item', 'channels' => ['screen']],
        ]]);

        $actions = $this->get(route('zz.items.edit', ['modelId' => $this->item->id]))->assertOk()->inertiaProps('detail.page.actions');

        expect(array_column($actions, 'label'))->toBe(['People']);
    });

    it('narrow a row action, a bulk action, a tile and a lookup alike', function (): void {
        $config = ScreenChannels::narrow([
            'bulkActions' => [['action' => 'a'], ['action' => 'b', 'channels' => ['screen']]],
            'relations' => [['label' => 'T', 'channels' => ['screen']]],
            'lookups' => ['plain', ['lookup' => 'kept', 'channels' => ['agent']], ['lookup' => 'left_out', 'channels' => ['mcp']]],
            'columns' => [['field' => 'action', 'actions' => [['action' => 'c', 'channels' => ['mcp']], ['action' => 'd']]]],
        ], ResourceContext::AGENT);

        expect($config)->toBe([
            'bulkActions' => [['action' => 'a']],
            'relations' => [],
            'lookups' => ['plain', 'kept'],
            'columns' => [['field' => 'action', 'actions' => [['action' => 'd']]]],
        ]);
    });
});

describe('a step of the quick menu', function (): void {
    beforeEach(function (): void {
        $this->quickMenu = appConfigsPath('quick-menu.yml');
        $this->shipped = File::exists($this->quickMenu) ? File::get($this->quickMenu) : null;
    });

    afterEach(function (): void {
        $this->shipped === null ? File::delete($this->quickMenu) : File::put($this->quickMenu, $this->shipped);
        StaticConfigHelper::flushRuntimeCaches();
    });

    it('is offered to an agent only while its entry names the channel', function (array $entry, array $agent, array $mcp): void {
        File::put($this->quickMenu, Yaml::dump(['buttons' => [['key' => 'zz', 'actions' => [['resource' => 'zz_screen_item', 'action' => 'mark_zz_item_done', ...$entry]]]]], 8));
        StaticConfigHelper::flushRuntimeCaches();

        expect(QuickMenuConfig::actionsOf('zz_screen_item', ResourceContext::AGENT))->toBe($agent)
            ->and(QuickMenuConfig::actionsOf('zz_screen_item', ResourceContext::MCP))->toBe($mcp);
    })->with([
        'no channels' => [[], [], ['mark_zz_item_done']],
        'agent named' => [['channels' => ['agent']], ['mark_zz_item_done'], []],
    ]);
});

describe('the copy of the project', function (): void {
    beforeEach(function (): void {
        $this->module = base_path('app-modules/zz-channel-module');
        File::ensureDirectoryExists("{$this->module}/app-configs/zzscreen/lists");
        File::put("{$this->module}/app-configs/zzscreen/lists/zz-screen-items-list.yml", "title: Shipped\nchannels:\n  - screen\ncolumns: []\n");
        StaticConfigHelper::clearModuleSourceCache();
    });

    afterEach(function (): void {
        File::deleteDirectory($this->module);
        StaticConfigHelper::clearModuleSourceCache();
    });

    it('closes a channel the file of the module opens', function (): void {
        $this->writeItemList(['channels' => ['mcp']]);

        expect(StaticConfigHelper::opensOn('list', 'zzscreen::zz-screen-items-list', ResourceContext::SCREEN))->toBeFalse()
            ->and(StaticConfigHelper::opensOn('list', 'zzscreen::zz-screen-items-list', ResourceContext::MCP))->toBeTrue();
    });

    it('leaves the file of the module to count while there is none', function (): void {
        File::delete(appConfigsPath('zzscreen/lists/zz-screen-items-list.yml'));
        StaticConfigHelper::flushRuntimeCaches();

        expect(StaticConfigHelper::opensOn('list', 'zzscreen::zz-screen-items-list', ResourceContext::SCREEN))->toBeTrue()
            ->and(StaticConfigHelper::opensOn('list', 'zzscreen::zz-screen-items-list', ResourceContext::MCP))->toBeFalse();
    });
});

describe('noerd:lint', function (): void {
    it('reports an unknown channel and a file that names none', function (): void {
        $this->writeItemList(['channels' => ['web']]);
        $this->writeItemDetail(['channels' => []]);

        $issues = zzChannelIssues('channels')->mapWithKeys(fn(array $issue): array => [basename(dirname($issue['file'])) => $issue['severity']]);

        expect($issues->all())->toEqualCanonicalizing(['lists' => ConfigLinter::ERROR, 'details' => ConfigLinter::ERROR]);
    });

    it('reports the channels of an entry that are unknown, empty or closed by the file', function (): void {
        $this->writeItemDetail(['channels' => ['screen', 'mcp'], 'actions' => [
            ['label' => 'A', 'route' => 'zz.items.index', 'channels' => ['robot']],
            ['label' => 'B', 'route' => 'zz.items.index', 'channels' => []],
            ['label' => 'C', 'route' => 'zz.items.index', 'channels' => ['screen', 'agent']],
            ['label' => 'D', 'route' => 'zz.items.index', 'channels' => ['screen']],
        ]]);

        expect(zzChannelIssues('].channels')->pluck('severity', 'location')->all())->toMatchArray([
            'actions[0].channels' => ConfigLinter::ERROR,
            'actions[1].channels' => ConfigLinter::ERROR,
            'actions[2].channels' => ConfigLinter::WARNING,
        ])->not->toHaveKey('actions[3].channels');
    });

    it('warns of the REST API on a dialog, a custom page or a step, which it never serves', function (): void {
        $this->writeItemDetail(['actions' => [
            ['label' => 'Archive', 'dialog' => 'archive_zz_item', 'channels' => ['screen', 'api']],
            ['label' => 'All', 'route' => 'zz.items.index', 'channels' => ['screen', 'api']],
        ]]);
        $this->writeItemDialog('archive_zz_item', [['field' => 'reason', 'type' => 'text']], ['channels' => ['screen', 'api']]);
        File::ensureDirectoryExists(appConfigsPath('zzscreen/custom'));
        File::put(appConfigsPath('zzscreen/custom/zz-item-sheet.yml'), "title: Sheet\naccess: members\nchannels:\n  - screen\n  - api\n");

        $warnings = zzChannelIssues('The REST API serves');

        expect($warnings->map(fn(array $issue): string => basename(dirname($issue['file'])) . ' ' . $issue['location'])->all())
            ->toEqualCanonicalizing(['details actions[0].channels', 'dialogs channels', 'custom channels'])
            ->and($warnings->pluck('severity')->unique()->all())->toBe([ConfigLinter::WARNING]);
    });

    it('warns wherever a YAML links a list without a page or picks from it', function (): void {
        app(RelationFieldRegistryService::class)->register('zzClosedRelation', new RelationFieldDefinition(listRoute: 'zz.items.index'));
        $this->writeItemList(['channels' => ['mcp']]);
        $this->writeItemDetail([
            'actions' => [['label' => 'All', 'route' => 'zz.items.index'], ['label' => 'New', 'route' => 'zz.items.create']],
            'fields' => [['field' => 'title', 'type' => 'zzClosedRelation']],
        ]);

        expect(zzChannelIssues('leaves `screen` out')->pluck('severity', 'location')->all())
            ->toBe(['actions.0.route' => ConfigLinter::WARNING, 'fields[title]' => ConfigLinter::WARNING]);
    });
});
