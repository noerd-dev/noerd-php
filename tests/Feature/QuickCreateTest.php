<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Presenters\DetailPresenter;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Shell\ShellRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

final class ZzQuickCreateTenantResource extends ModelResource
{
    public static function model(): string
    {
        return NoerdTenant::class;
    }
}

function zzQuickCreateDetail(?int $modelId, array $layout): array
{
    app(ResourceRegistry::class)->register(ZzQuickCreateTenantResource::class, 'zz_quick_tenant', [
        'plural' => 'zz_quick_tenants',
        'label' => 'tenant',
        'fields' => [
            'name' => ['type' => 'string'],
            'domain' => ['type' => 'string', 'nullable' => true],
            'note' => ['type' => 'string', 'nullable' => true],
        ],
    ]);

    $user = createNoerdUserForApp('ZZQUICK', profile: Profile::Admin);
    $context = new ResourceContext((int) $user->selected_tenant_id, ResourceContext::SCREEN, user: $user);

    return app(DetailPresenter::class)->present(
        app(ResourceRegistry::class)->get('zz_quick_tenant'),
        $context,
        $layout,
        $modelId === null ? [] : ['id' => $modelId],
        $modelId,
        ['save' => '/save', 'destroy' => '/destroy', 'index' => '/index'],
    );
}

/**
 * @return array{fields: list<string>, tabs: int, panels: int}
 */
function zzQuickCreateForm(?int $modelId, bool $quickCreate = true): array
{
    $detail = zzQuickCreateDetail($modelId, [
        'quickCreate' => $quickCreate,
        'tabs' => [['number' => 1, 'label' => 'Main'], ['number' => 2, 'label' => 'More']],
        'fields' => [
            ['field' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'tab' => 2],
            ['field' => 'domain', 'label' => 'Domain', 'type' => 'text', 'quickCreate' => true],
            ['field' => 'note', 'label' => 'Note', 'type' => 'text'],
        ],
    ]);

    $names = [];
    array_walk_recursive($detail['form']['panels'], function (mixed $value, string|int $key) use (&$names): void {
        if ($key === 'name' && is_string($value)) {
            $names[] = $value;
        }
    });

    return ['fields' => array_values(array_unique($names)), 'tabs' => count($detail['form']['tabs']), 'panels' => count($detail['form']['panels'])];
}

it('shows only the required and the flagged fields of a new record, in one panel without tabs', function (): void {
    $form = zzQuickCreateForm(null);

    expect($form['fields'])->toContain('name', 'domain')->not->toContain('note')
        ->and($form['tabs'])->toBe(0)
        ->and($form['panels'])->toBe(1);
});

it('shows the full form with its tabs everywhere else', function (?int $modelId, bool $quickCreate): void {
    $form = zzQuickCreateForm($modelId, $quickCreate);

    expect($form['fields'])->toContain('name', 'domain', 'note')
        ->and($form['tabs'])->toBe(2);
})->with([
    'an existing record' => [1, true],
    'a new record without `quickCreate:`' => [null, false],
]);

it('keeps the required and the flagged fields inside a block, and drops a block without any', function (): void {
    $detail = zzQuickCreateDetail(null, [
        'quickCreate' => true,
        'fields' => [
            ['type' => 'block', 'title' => 'Data', 'fields' => [
                ['field' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['field' => 'note', 'label' => 'Note', 'type' => 'text'],
            ]],
            ['type' => 'block', 'title' => 'More', 'fields' => [['field' => 'domain', 'label' => 'Domain', 'type' => 'text']]],
        ],
    ]);

    $fields = $detail['form']['panels'][0]['block']['fields'];

    expect($fields)->toHaveCount(1)
        ->and(array_column($fields[0]['block']['fields'], 'name'))->toBe(['name']);
});

it('stacks the short form, whatever columns and theme the YAML names', function (): void {
    $detail = zzQuickCreateDetail(null, [
        'quickCreate' => true,
        'theme' => 'compact',
        'cols' => 4,
        'fields' => [
            ['field' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'span' => 2, 'theme' => 'numbered'],
            ['type' => 'block', 'title' => 'More', 'quickCreate' => true, 'span' => 2, 'cols' => 2, 'theme' => 'compact', 'fields' => [
                ['field' => 'domain', 'label' => 'Domain', 'type' => 'text', 'span' => 1],
            ]],
        ],
    ]);

    $block = $detail['form']['panels'][0]['block'];
    $nested = $block['fields'][1]['block'];

    expect($detail['page']['theme'])->toBe('default')
        ->and([$block['theme'], $block['cols'], $nested['theme'], $nested['cols']])->toBe(['default', '12', 'default', '12'])
        ->and(array_column([...$block['fields'], ...$nested['fields']], 'span'))->toBe([12, 12, 12])
        ->and([$block['fields'][0]['theme'], $nested['fields'][0]['theme']])->toBe(['default', 'default']);
});

it('tells the frontend that the form is the short one', function (?int $modelId, bool $quickCreate, bool $short): void {
    $detail = zzQuickCreateDetail($modelId, [
        'quickCreate' => $quickCreate,
        'fields' => [['field' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true]],
    ]);

    expect($detail['page']['quickCreate'])->toBe($short);
})->with([
    'a new record' => [null, true, true],
    'an existing record' => [1, true, false],
    'a new record without `quickCreate:`' => [null, false, false],
]);

it('shows the header tools of the modules only above the full form', function (): void {
    app(ShellRegistry::class)->headerTool('zz.layout', fn(): array => ['label' => 'Layout', 'icon' => 'columns', 'url' => '/zz/layout']);

    $layout = ['quickCreate' => true, 'fields' => [['field' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true]]];

    expect(zzQuickCreateDetail(null, $layout)['page']['tools'])->toBe([])
        ->and(array_column(zzQuickCreateDetail(1, $layout)['page']['tools'], 'key'))->toContain('zz.layout')
        ->and(array_column(zzQuickCreateDetail(null, [...$layout, 'quickCreate' => false])['page']['tools'], 'key'))->toContain('zz.layout');
});
