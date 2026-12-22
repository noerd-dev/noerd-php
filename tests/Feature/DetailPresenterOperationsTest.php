<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Presenters\DetailPresenter;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

final class ZzPresenterTenantResource extends ModelResource
{
    protected string|false|null $listYaml = 'zzpresenter::zz-presenter-tenants-list';

    public static function model(): string
    {
        return NoerdTenant::class;
    }
}

afterEach(fn() => File::deleteDirectory(appConfigsPath('zzpresenter')));

it('offers an administrator only the writes the resource has', function (array $operations, bool $canSave, bool $canDelete, bool $hasShortcuts): void {
    writeScreenYaml('zzpresenter::zz-presenter-tenants-list', ['access' => 'admin']);
    app(ResourceRegistry::class)->register(ZzPresenterTenantResource::class, 'zz_presenter_tenant', [
        'plural' => 'zz_presenter_tenants',
        'label' => 'tenant',
        'operations' => $operations,
    ]);
    $user = createNoerdUserForApp('ZZPRESENTER', profile: Profile::Admin);

    $page = app(DetailPresenter::class)->present(
        app(ResourceRegistry::class)->get('zz_presenter_tenant'),
        new ResourceContext((int) $user->selected_tenant_id, ResourceContext::SCREEN, user: $user),
        ['fields' => []],
        ['id' => 1],
        1,
        ['save' => '/save', 'destroy' => '/destroy', 'index' => '/index'],
    )['page'];

    expect($page['canSave'])->toBe($canSave)
        ->and($page['canDelete'])->toBe($canDelete)
        ->and((array) $page['shortcuts'] !== [])->toBe($hasShortcuts);
})->with([
    'a read-only resource' => [['list', 'get'], false, false, false],
    'one that updates' => [['list', 'get', 'update'], true, false, true],
    'one that updates and deletes' => [['list', 'get', 'update', 'delete'], true, true, true],
]);
