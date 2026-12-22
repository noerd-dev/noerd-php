<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;
use Noerd\Traits\GuardedByObjectPermission;

uses(TestCase::class, RefreshDatabase::class);

class ZzGuardedRecord extends Model
{
    use GuardedByObjectPermission;

    protected $table = 'zz_guarded_records';

    protected $guarded = [];
}

class ZzUnguardedRecord extends Model
{
    protected $table = 'zz_guarded_records';

    protected $guarded = [];
}

beforeEach(function (): void {
    Schema::create('zz_guarded_records', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->integer('amount')->default(0);
        $table->timestamps();
    });
    $this->reopenTransaction();

    $this->actingAs(NoerdUser::factory()->adminUser()->create());

    ZzGuardedRecord::create(['name' => 'Zz One', 'amount' => 10]);
    ZzGuardedRecord::create(['name' => 'Zz Two', 'amount' => 32]);
});

afterEach(fn() => Schema::dropIfExists('zz_guarded_records'));

it('leaves every query untouched while reading is allowed', function (): void {
    expect(ZzGuardedRecord::query()->count())->toBe(2)
        ->and((int) ZzGuardedRecord::query()->sum('amount'))->toBe(42)
        ->and(ZzGuardedRecord::query()->pluck('name')->all())->toBe(['Zz One', 'Zz Two']);
});

it('yields nothing, aggregates included, while reading is denied', function (): void {
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(?NoerdUser $user, string $modelClass): bool => $modelClass !== ZzGuardedRecord::class);

    expect(ZzGuardedRecord::query()->count())->toBe(0)
        ->and((int) ZzGuardedRecord::query()->sum('amount'))->toBe(0)
        ->and(ZzGuardedRecord::query()->first())->toBeNull()
        ->and(ZzUnguardedRecord::query()->count())->toBe(2);
});

it('reads past the guard only without its named scope', function (): void {
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => false);

    expect(ZzGuardedRecord::query()->count())->toBe(0)
        ->and(ZzGuardedRecord::withoutGlobalScope(ZzGuardedRecord::OBJECT_READ_GUARD_SCOPE)->count())->toBe(2);
});
