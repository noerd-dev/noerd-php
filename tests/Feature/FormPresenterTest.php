<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Presenters\DetailPresenter;
use Noerd\Resources\Field;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceExtension;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

final class ZzUndeclaredFieldResource extends ModelResource
{
    public static function model(): string
    {
        return NoerdTenant::class;
    }
}

final class ZzUndeclaredFieldExtension extends ResourceExtension
{
    public function __construct(private readonly bool $applies) {}

    public function appliesTo(): bool
    {
        return $this->applies;
    }

    public function fields(): array
    {
        return [Field::number('vat_rate')->nullable()];
    }
}

/**
 * @return array<string, mixed>
 */
function zzUndeclaredForm(bool $extensionApplies): array
{
    $resourceRegistry = app(ResourceRegistry::class);
    $resourceRegistry->register(ZzUndeclaredFieldResource::class, 'zz_undeclared', [
        'plural' => 'zz_undeclareds',
        'label' => 'tenant',
        'fields' => ['name' => ['type' => 'string']],
    ]);
    $resourceRegistry->extend('zz_undeclared', new ZzUndeclaredFieldExtension($extensionApplies));

    $user = createNoerdUserForApp('ZZUNDECLARED', profile: Profile::Admin);

    return app(DetailPresenter::class)->present(
        $resourceRegistry->get('zz_undeclared'),
        new ResourceContext((int) $user->selected_tenant_id, ResourceContext::SCREEN, user: $user),
        [
            'tabs' => [['number' => 1, 'label' => 'Main'], ['number' => 2, 'label' => 'Accounting'], ['number' => 3, 'label' => 'Notes']],
            'fields' => [
                ['field' => 'name', 'label' => 'Name', 'type' => 'text'],
                ['type' => 'spacer', 'span' => 6],
                ['type' => 'block', 'title' => 'Rates', 'fields' => [['field' => 'vat_rate', 'label' => 'VAT', 'type' => 'number']]],
                ['field' => 'vat_rate', 'label' => 'VAT', 'type' => 'number', 'tab' => 2],
                ['field' => 'name', 'label' => 'Name', 'type' => 'text', 'tab' => 3],
            ],
        ],
        ['id' => 1],
        1,
        ['save' => '/save', 'destroy' => '/destroy', 'index' => '/index'],
    )['form'];
}

it('leaves out a field no extension declares in the tenant, with the block and the tab it empties', function (): void {
    $form = zzUndeclaredForm(extensionApplies: false);

    expect($form['fields'])->toBe(['name'])
        ->and(array_column($form['tabs'], 'number'))->toBe([1, 3])
        ->and(array_column($form['panels'], 'number'))->toBe([1, 3])
        ->and($form['panels'][0]['block']['fields'])->toHaveCount(2);
});

it('shows the field with its block and its tab where the extension applies', function (): void {
    $form = zzUndeclaredForm(extensionApplies: true);

    expect($form['fields'])->toBe(['name', 'vat_rate'])
        ->and(array_column($form['tabs'], 'number'))->toBe([1, 2, 3])
        ->and($form['panels'][0]['block']['fields'])->toHaveCount(3);
});

it('keeps the first tab, also without a field', function (): void {
    $layout = [
        'tabs' => [['number' => 1, 'label' => 'Main'], ['number' => 2, 'label' => 'Accounting'], ['number' => 3, 'label' => 'Notes']],
        'fields' => [['field' => 'note', 'type' => 'text', 'tab' => 3]],
    ];
    $detailPresenter = app(DetailPresenter::class);

    expect(array_column($detailPresenter->tabs($layout, null, []), 'number'))->toBe([1, 3])
        ->and(array_column($detailPresenter->panels($layout, null, [], false), 'number'))->toBe([1, 3]);
});
