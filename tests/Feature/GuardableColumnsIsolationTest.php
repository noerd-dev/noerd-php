<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// Eloquent keeps the columns a model may fill for the whole process, and a host adds columns of its own.
it('forgets the fillable columns of the models before and after every test', function (): void {
    $remember = Closure::bind(static fn(): array => Model::$guardableColumns[NoerdTenant::class] = ['id'], null, Model::class);
    $remembered = Closure::bind(static fn(): array => Model::$guardableColumns, null, Model::class);

    $remember();
    expect((new NoerdTenant())->fill(['name' => 'Zz Tenant'])->name)->toBeNull();

    $this->tearDown();
    expect($remembered())->not->toHaveKey(NoerdTenant::class);

    $remember();
    $this->setUp();
    expect((new NoerdTenant())->fill(['name' => 'Zz Tenant'])->name)->toBe('Zz Tenant');
});
