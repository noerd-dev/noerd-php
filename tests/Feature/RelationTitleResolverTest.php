<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\RelationTitleResolverService;
use Noerd\Tests\TestCase;
use Noerd\Traits\NoerdModel;

uses(TestCase::class, RefreshDatabase::class);

class ZzTitledWidget extends Model
{
    protected $guarded = [];
}

class ZzTitledGadget extends Model
{
    use NoerdModel;

    protected $guarded = [];
}

function zzWidgetRelation(?Closure $titleResolver = null): void
{
    app(RelationFieldRegistryService::class)->register('zzTitledWidgetRelation', RelationFieldDefinition::model('zz.widgets.index', modelClass: ZzTitledWidget::class, titleResolver: $titleResolver));
}

function zzGadgetId(?string $name, int $tenantId): int
{
    return DB::table('zz_titled_gadgets')->insertGetId(['tenant_id' => $tenantId, 'name' => $name]);
}

beforeEach(function (): void {
    $user = NoerdUser::factory()->withExampleTenant()->create();
    $this->actingAs($user);
    $this->tenantId = (int) $user->selected_tenant_id;

    Schema::create('zz_titled_widgets', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
    });
    Schema::create('zz_titled_gadgets', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->nullable();
        $table->string('name')->nullable();
        $table->timestamps();
    });

    $this->relationTitleResolverService = app(RelationTitleResolverService::class);
});

afterEach(function (): void {
    Schema::dropIfExists('zz_titled_widgets');
    Schema::dropIfExists('zz_titled_gadgets');
    Relation::morphMap([], false);
});

describe('title', function (): void {
    it('comes from the registered relation type', function (): void {
        $widget = ZzTitledWidget::create(['name' => 'Erika Musterfrau']);
        zzWidgetRelation();

        expect($this->relationTitleResolverService->title('zz_titled_widget_id', $widget->id))->toBe('Erika Musterfrau');
    });

    it('is written by the title resolver of the relation type', function (): void {
        $widget = ZzTitledWidget::create(['name' => 'Erika Musterfrau']);
        zzWidgetRelation(fn(ZzTitledWidget $widget): string => "No. {$widget->id}: {$widget->name}");

        expect($this->relationTitleResolverService->title('zz_titled_widget_id', $widget->id))->toBe("No. {$widget->id}: Erika Musterfrau");
    });

    it('is the name in the table the column is called after without a relation type', function (): void {
        expect($this->relationTitleResolverService->title('zz_titled_gadget_id', zzGadgetId('Pizza Salami', $this->tenantId)))->toBe('Pizza Salami');
    });

    it('is the id where there is no name, no row or no table', function (): void {
        $unnamed = zzGadgetId('', $this->tenantId);

        expect($this->relationTitleResolverService->title('zz_titled_gadget_id', $unnamed))->toBe((string) $unnamed)
            ->and($this->relationTitleResolverService->title('zz_titled_gadget_id', 999999))->toBe('999999')
            ->and($this->relationTitleResolverService->title('zz_missing_id', 42))->toBe('42');
    });

    it('is null for an empty value and a column that is no foreign key', function (string $column, mixed $value): void {
        expect($this->relationTitleResolverService->title($column, $value))->toBeNull();
    })->with([
        'null' => ['zz_titled_gadget_id', null],
        'an empty text' => ['zz_titled_gadget_id', ''],
        'another column' => ['name', 5],
    ]);
});

describe('prime', function (): void {
    it('reads the titles of a whole page with one query', function (): void {
        $ids = array_map(fn(string $name): int => zzGadgetId($name, $this->tenantId), ['Alpha', 'Beta', 'Gamma']);
        $this->relationTitleResolverService->prime('zz_titled_gadget_id', $ids);

        DB::enableQueryLog();

        expect(array_map(fn(int $id): ?string => $this->relationTitleResolverService->title('zz_titled_gadget_id', $id), $ids))->toBe(['Alpha', 'Beta', 'Gamma'])
            ->and(DB::getQueryLog())->toBe([]);
    });

    it('takes the relation type first and the id for a missing record', function (): void {
        $widget = ZzTitledWidget::create(['name' => 'Erika Musterfrau']);
        zzWidgetRelation();

        $this->relationTitleResolverService->prime('zz_titled_widget_id', [$widget->id, 999999, null, '']);

        expect($this->relationTitleResolverService->title('zz_titled_widget_id', $widget->id))->toBe('Erika Musterfrau')
            ->and($this->relationTitleResolverService->title('zz_titled_widget_id', 999999))->toBe('999999');
    });
});

describe('reading permissions', function (): void {
    it('reads no table without a model and a tenant_id column', function (): void {
        $widget = ZzTitledWidget::create(['name' => 'Shared Secret']);

        expect($this->relationTitleResolverService->title('zz_titled_widget_id', $widget->id))->toBe((string) $widget->id);
    });

    it('names no record of another tenant, primed or not', function (bool $primed): void {
        $own = zzGadgetId('Own', $this->tenantId);
        $foreign = zzGadgetId('Foreign', $this->tenantId + 1000);

        if ($primed) {
            $this->relationTitleResolverService->prime('zz_titled_gadget_id', [$own, $foreign]);
        }

        expect($this->relationTitleResolverService->title('zz_titled_gadget_id', $own))->toBe('Own')
            ->and($this->relationTitleResolverService->title('zz_titled_gadget_id', $foreign))->toBe((string) $foreign);
    })->with(['primed' => true, 'alone' => false]);

    it('asks the read permission of the relation type', function (): void {
        $widget = ZzTitledWidget::create(['name' => 'Erika Musterfrau']);
        zzWidgetRelation();
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(NoerdUser $user, string $modelClass): bool => $modelClass !== ZzTitledWidget::class);

        expect($this->relationTitleResolverService->title('zz_titled_widget_id', $widget->id))->toBe((string) $widget->id);
    });

    it('asks the read permission of the model a morph map names for the table', function (): void {
        Relation::morphMap(['zz_titled_gadget' => ZzTitledGadget::class]);
        $id = zzGadgetId('Secret', $this->tenantId);
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(NoerdUser $user, string $modelClass): bool => $modelClass !== ZzTitledGadget::class);

        expect($this->relationTitleResolverService->title('zz_titled_gadget_id', $id))->toBe((string) $id);
    });

    it('names only the tenants the person works in', function (): void {
        $own = NoerdTenant::query()->findOrFail($this->tenantId);
        $foreign = NoerdTenant::factory()->create(['name' => 'Foreign Tenant']);

        expect($this->relationTitleResolverService->title('tenant_id', $own->id))->toBe($own->name)
            ->and($this->relationTitleResolverService->title('tenant_id', $foreign->id))->toBe((string) $foreign->id);
    });
});
