<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Noerd\Contracts\DefinesPositionColumns;
use Noerd\Data\Positions\PositionColumn;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\Positions\PositionColumnResolverService;
use Noerd\Services\PositionTableRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

class ZzPosition extends Model
{
    protected $table = 'zz_positions';

    protected $guarded = [];

    protected $casts = [
        'wishes' => 'array',
        'delivered_on' => 'date',
    ];
}

class ZzPositionColumns implements DefinesPositionColumns
{
    public function columns(string $modelClass): array
    {
        return [
            PositionColumn::make('quantity')->number()->width('xs'),
            PositionColumn::make('price')->number('0.01'),
            PositionColumn::make('total')->number()->readOnly(),
        ];
    }

    public function forbidden(): array
    {
        return ['invoice_id', 'total_tax'];
    }
}

/**
 * @param  array<int, mixed>|null  $columns
 * @return array<int, string>
 */
function zzResolvedFields(?array $columns): array
{
    $layout = $columns === null ? [] : ['positions' => ['columns' => $columns]];

    return array_map(
        fn(PositionColumn $column): string => $column->field,
        app(PositionColumnResolverService::class)->resolve(new ZzPositionColumns(), ZzPosition::class, $layout),
    );
}

/**
 * @param  array<int, mixed>  $columns
 * @return array<int, array<string, mixed>>
 */
function zzResolvedArrays(array $columns): array
{
    return array_map(
        fn(PositionColumn $column): array => $column->toArray(),
        app(PositionColumnResolverService::class)->resolve(new ZzPositionColumns(), ZzPosition::class, ['positions' => ['columns' => $columns]]),
    );
}

beforeEach(function (): void {
    SchemaColumnCache::clear();

    Schema::create('zz_positions', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->nullable();
        $table->unsignedBigInteger('invoice_id')->nullable();
        $table->decimal('quantity', 10, 2)->default(1);
        $table->string('name')->nullable();
        $table->decimal('price', 10, 2)->default(0);
        $table->decimal('total', 10, 2)->default(0);
        $table->decimal('total_tax', 10, 2)->default(0);
        $table->string('comment')->nullable();
        $table->json('wishes')->nullable();
        $table->date('delivered_on')->nullable();
        $table->boolean('express')->default(false);
        $table->string('unit')->nullable();
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('zz_positions');
    SchemaColumnCache::clear();
});

describe('columns of a position table', function (): void {
    it('shows only the catalog columns, all locked, without a positions block', function (): void {
        $columns = app(PositionColumnResolverService::class)->resolve(new ZzPositionColumns(), ZzPosition::class, []);

        expect(array_map(fn(PositionColumn $column): string => $column->field, $columns))->toBe(['quantity', 'price', 'total'])
            ->and(array_filter($columns, fn(PositionColumn $column): bool => ! $column->locked))->toBeEmpty();
    });

    it('takes every other column and the order from the YAML', function (): void {
        expect(zzResolvedFields([
            ['field' => 'price'],
            ['field' => 'name'],
            ['field' => 'quantity'],
            ['field' => 'total'],
        ]))->toBe(['price', 'name', 'quantity', 'total']);
    });

    it('inserts an omitted catalog column after its nearest present predecessor', function (): void {
        expect(zzResolvedFields([
            ['field' => 'comment'],
            ['field' => 'price'],
        ]))->toBe(['quantity', 'comment', 'price', 'total']);
    });

    it('changes only the label and the width of a catalog column', function (): void {
        $price = collect(zzResolvedArrays([
            [
                'field' => 'price',
                'label' => 'Unit Price',
                'width' => 'lg',
                'type' => 'text',
                'readOnly' => true,
                'step' => '1',
            ],
        ]))->firstWhere('field', 'price');

        expect($price)
            ->label->toBe('Unit Price')
            ->width->toBe('lg')
            ->type->toBe('number')
            ->readOnly->toBeFalse()
            ->step->toBe('0.01')
            ->locked->toBeTrue();
    });

    it('adds a column of the table with its declared type and read-only flag', function (): void {
        $columns = collect(zzResolvedArrays([
            ['field' => 'comment', 'label' => 'Comment'],
            ['field' => 'wishes', 'label' => 'Wishes', 'readOnly' => true],
            ['field' => 'unit', 'type' => 'select', 'options' => [['value' => 'kg', 'label' => 'Kilogram']]],
            ['field' => 'express', 'type' => 'checkbox'],
        ]))->keyBy('field');

        expect($columns['comment'])->type->toBe('text')->width->toBe('md')->locked->toBeFalse()
            ->and($columns['wishes'])->label->toBe('Wishes')->readOnly->toBeTrue()
            ->and($columns['unit'])->type->toBe('select')->options->toBe([['value' => 'kg', 'label' => 'Kilogram']])
            ->and($columns['express']['type'])->toBe('checkbox')
            ->and($columns->keys()->all())->toContain('quantity', 'price', 'total');
    });

    it('takes the options of a select from its picklist', function (): void {
        app(PicklistRegistryService::class)->register('zzUnits', fn(): array => ['kg' => 'Kilogram', 'pc' => 'Piece']);

        $columns = collect(zzResolvedArrays([
            ['field' => 'unit', 'type' => 'select', 'options' => ['picklist' => 'zzUnits'], 'placeholder' => '-'],
        ]))->keyBy('field');

        expect($columns['unit'])
            ->options->toBe([['value' => 'kg', 'label' => 'Kilogram'], ['value' => 'pc', 'label' => 'Piece']])
            ->placeholder->toBe('-');
    });

    it('logs an unknown picklist and offers nothing', function (): void {
        Log::spy();

        expect(collect(zzResolvedArrays([['field' => 'unit', 'type' => 'select', 'options' => ['picklist' => 'zzMissing']]]))->firstWhere('field', 'unit')['options'])
            ->toBe([]);

        Log::shouldHaveReceived('warning')->once();
    });

    it('labels a column without a label after its field', function (): void {
        expect(collect(zzResolvedArrays([['field' => 'delivered_on', 'type' => 'date']]))->firstWhere('field', 'delivered_on')['label'])
            ->toBe('Delivered On');
    });

    it('drops every invalid entry with a warning', function (): void {
        Log::spy();

        expect(zzResolvedFields([
            ['field' => 'name'],
            ['field' => 'does_not_exist'],
            ['field' => 'id'],
            ['field' => 'tenant_id'],
            ['field' => 'created_at'],
            ['field' => 'invoice_id'],
            ['field' => 'total_tax'],
            ['label' => 'No field'],
            ['field' => 'name', 'label' => 'Duplicate'],
        ]))->toBe(['quantity', 'price', 'total', 'name']);

        Log::shouldHaveReceived('warning')->times(8);
    });

    it('draws a column of an unknown type as text and logs it', function (): void {
        Log::spy();

        expect(collect(zzResolvedArrays([['field' => 'comment', 'type' => 'zz-unknown']]))->firstWhere('field', 'comment')['type'])->toBe('text');

        Log::shouldHaveReceived('warning')->once();
    });

    it('takes the step and the placeholder of a YAML column', function (): void {
        $columns = collect(zzResolvedArrays([['field' => 'comment', 'type' => 'number', 'step' => '0.5', 'placeholder' => 'How much']]))->keyBy('field');

        expect($columns['comment'])->toMatchArray(['step' => '0.5', 'placeholder' => 'How much']);
    });

    it('offers every further column of the table with the type of its schema', function (): void {
        $addable = collect(app(PositionColumnResolverService::class)->addableColumns(new ZzPositionColumns(), ZzPosition::class))->keyBy('field');

        expect($addable->keys()->all())->toBe(['name', 'comment', 'wishes', 'delivered_on', 'express', 'unit'])
            ->and($addable['name'])->toBe(['field' => 'name', 'label' => 'Name', 'type' => 'text'])
            ->and($addable['wishes'])->type->toBe('text')->readOnly->toBeTrue()
            ->and($addable['delivered_on']['type'])->toBe('date')
            ->and($addable['express']['type'])->toBe('checkbox');
    });
});

describe('a position column', function (): void {
    it('reads back what it wrote as an array', function (): void {
        $column = PositionColumn::make('unit')
            ->label('Unit')
            ->width('sm')
            ->options(['kg' => 'Kilogram', 'pc' => 'Piece'])
            ->placeholder('-')
            ->readOnly()
            ->step(2);

        expect(PositionColumn::fromArray($column->toArray())->toArray())->toBe($column->toArray())
            ->and($column->type)->toBe('select')
            ->and($column->options)->toBe([['value' => 'kg', 'label' => 'Kilogram'], ['value' => 'pc', 'label' => 'Piece']]);
    });

    it('gets its type from a shorthand', function (): void {
        expect(PositionColumn::make('a')->number(1)->toArray())->type->toBe('number')->step->toBe(1)
            ->and(PositionColumn::make('a')->date()->type)->toBe('date')
            ->and(PositionColumn::make('a')->checkbox()->type)->toBe('checkbox')
            ->and(PositionColumn::make('a')->options(['x' => 'X'])->toArray())->type->toBe('select')->options->toBe([['value' => 'x', 'label' => 'X']]);
    });
});

it('registers a position table under the bare component name', function (): void {
    $positionTableRegistryService = new PositionTableRegistryService();
    $positionTableRegistryService->register('zzmodule::zz-order-detail', ZzPositionColumns::class, ZzPosition::class);

    expect($positionTableRegistryService->get('other::zz-order-detail'))->toBe(['catalog' => ZzPositionColumns::class, 'model' => ZzPosition::class])
        ->and($positionTableRegistryService->get('zz-unknown-detail'))->toBeNull();
});
