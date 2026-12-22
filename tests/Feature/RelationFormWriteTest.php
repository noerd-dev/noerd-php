<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Noerd\Data\RelationFormDefinition;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Models\NoerdUser;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\TestCase;
use Noerd\Traits\BelongsToTenant;

uses(TestCase::class, RefreshDatabase::class);

class ZzRfPartner extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_rf_partners';

    protected $guarded = [];
}

class ZzRfOwner extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_rf_owners';

    protected $guarded = [];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(ZzRfPartner::class, 'partner_id');
    }
}

class ZzRfOwnerResource extends ModelResource
{
    protected string|false|null $listYaml = 'zzrf::zz-rf-owners-list';

    protected string|false|null $detailYaml = 'zzrf::zz-rf-owner-detail';

    public static function model(): string
    {
        return ZzRfOwner::class;
    }

    public function relationForms(): array
    {
        return ['partner' => RelationFormDefinition::make('partner', ['name', 'city'])];
    }

    public function relatedColumns(): array
    {
        return ['partner' => ['name', 'city']];
    }
}

function zzRfContext(): ResourceContext
{
    return new ResourceContext((int) test()->tenantId, ResourceContext::MCP, user: NoerdAuth::user());
}

/**
 * Deny one ability on the partners alone.
 */
function zzRfDeny(string $gate): void
{
    Gate::define($gate, fn(?NoerdUser $user, string $modelClass): ?bool => $modelClass === ZzRfPartner::class ? false : null);
}

beforeEach(function (): void {
    $this->tenantId = actingAsNoerdUserForApp('ZZRF')->selected_tenant_id;

    Schema::create('zz_rf_partners', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->string('name');
        $table->string('city')->nullable();
        $table->timestamps();
    });
    Schema::create('zz_rf_owners', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->unsignedBigInteger('partner_id')->nullable();
        $table->string('title')->nullable();
        $table->timestamps();
    });

    writeScreenYaml('zzrf::zz-rf-owners-list', ['columns' => [['field' => 'title', 'label' => 'Title']]]);
    writeScreenYaml('zzrf::zz-rf-owner-detail', ['fields' => [
        ['field' => 'title', 'type' => 'text'],
        ['field' => 'partner.name', 'type' => 'text'],
        ['field' => 'partner.city', 'type' => 'text'],
    ]], 'detail');
    StaticConfigHelper::flushRuntimeCaches();
    app(ResourceRegistry::class)->register(ZzRfOwnerResource::class, 'zz_rf_owner', ['plural' => 'zz_rf_owners', 'label' => 'owner', 'channels' => ['mcp']]);
    $this->gateway = app(ResourceGateway::class);
});

afterEach(function (): void {
    Schema::dropIfExists('zz_rf_owners');
    Schema::dropIfExists('zz_rf_partners');
    File::deleteDirectory(appConfigsPath('zzrf'));
    StaticConfigHelper::flushRuntimeCaches();
});

it('refuses a new related record without a column its table needs', function (): void {
    expect(fn() => $this->gateway->create('zz_rf_owner', zzRfContext(), ['title' => 'A', 'partner' => ['city' => 'Berlin']]))
        ->toThrow(function (ValidationException $exception): void {
            expect(array_keys($exception->errors()))->toBe(['partner.name']);
        })
        ->and(ZzRfOwner::query()->count())->toBe(0)
        ->and($this->gateway->create('zz_rf_owner', zzRfContext(), ['title' => 'A', 'partner' => ['name' => 'Ada', 'city' => 'Berlin']])->partner?->name)->toBe('Ada');
});

it('changes a stored related record by the columns that were sent', function (): void {
    $owner = $this->gateway->create('zz_rf_owner', zzRfContext(), ['partner' => ['name' => 'Ada']]);

    $this->gateway->update('zz_rf_owner', zzRfContext(), $owner->id, ['partner' => ['city' => 'Rome']]);

    expect($owner->fresh()->partner->only(['name', 'city']))->toBe(['name' => 'Ada', 'city' => 'Rome']);
});

it('refuses a stale change of the related record alone, even within a second', function (): void {
    $this->freezeSecond();
    $owner = $this->gateway->create('zz_rf_owner', zzRfContext(), ['partner' => ['name' => 'Ada']]);
    $version = $this->gateway->read('zz_rf_owner', zzRfContext(), $owner->id)['version'];

    $this->gateway->update('zz_rf_owner', zzRfContext(), $owner->id, ['partner' => ['city' => 'Rome'], 'version' => $version]);

    expect(fn() => $this->gateway->update('zz_rf_owner', zzRfContext(), $owner->id, ['partner' => ['city' => 'Oslo'], 'version' => $version]))
        ->toThrow(fn(ResourceRefusedException $exception) => expect($exception->isConflict())->toBeTrue())
        ->and($owner->fresh()->partner->city)->toBe('Rome');
});

it('creates a related record only for a person who may create its type', function (): void {
    zzRfDeny(AccessHelper::OBJECT_CREATE_GATE);

    expect(fn() => $this->gateway->create('zz_rf_owner', zzRfContext(), ['title' => 'A', 'partner' => ['name' => 'Ada']]))
        ->toThrow(AuthorizationException::class)
        ->and(ZzRfPartner::query()->count())->toBe(0)
        ->and($this->gateway->create('zz_rf_owner', zzRfContext(), ['title' => 'Without partner'])->title)->toBe('Without partner');
});

it('changes a related record only for a person who may change its type', function (): void {
    $owner = $this->gateway->create('zz_rf_owner', zzRfContext(), ['partner' => ['name' => 'Ada']]);
    zzRfDeny(AccessHelper::OBJECT_WRITE_GATE);

    expect(fn() => $this->gateway->update('zz_rf_owner', zzRfContext(), $owner->id, ['partner' => ['city' => 'Rome']]))
        ->toThrow(AuthorizationException::class)
        ->and($owner->fresh()->partner->city)->toBeNull()
        ->and($this->gateway->update('zz_rf_owner', zzRfContext(), $owner->id, ['title' => 'Renamed'])->title)->toBe('Renamed');
});
