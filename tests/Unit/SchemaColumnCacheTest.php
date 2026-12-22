<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Tests\TestCase;

uses(TestCase::class);

afterEach(function (): void {
    Schema::dropIfExists('zz_columns');
    SchemaColumnCache::clear();
});

it('keeps the columns of one table name apart per connection', function (): void {
    config(['database.connections.zz_second' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    Schema::create('zz_columns', fn(Blueprint $table) => $table->string('name'));
    Schema::connection('zz_second')->create('zz_columns', fn(Blueprint $table) => $table->string('other'));
    SchemaColumnCache::clear();

    expect(SchemaColumnCache::hasColumn('zz_columns', 'name'))->toBeTrue()
        ->and(SchemaColumnCache::hasColumn('zz_columns', 'other'))->toBeFalse()
        ->and(SchemaColumnCache::hasColumn('zz_columns', 'other', 'zz_second'))->toBeTrue()
        ->and(SchemaColumnCache::hasColumn('zz_columns', 'name', 'zz_second'))->toBeFalse();
});
