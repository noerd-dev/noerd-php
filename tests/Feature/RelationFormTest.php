<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Noerd\Data\RelationFormDefinition;
use Noerd\Layout\RelationFormSync;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

class ZzFormOwner extends Model
{
    public $timestamps = false;

    protected $table = 'zz_form_owners';

    protected $guarded = [];

    public function home(): BelongsTo
    {
        return $this->belongsTo(ZzFormAddress::class, 'home_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(ZzFormAddress::class, 'owner_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(ZzFormAddress::class, 'owner_id');
    }
}

class ZzFormAddress extends Model
{
    public $timestamps = false;

    protected $table = 'zz_form_addresses';

    protected $guarded = [];
}

beforeEach(function (): void {
    Schema::create('zz_form_owners', function (Blueprint $table): void {
        $table->temporary();
        $table->id();
        $table->unsignedBigInteger('home_id')->nullable();
    });
    Schema::create('zz_form_addresses', function (Blueprint $table): void {
        $table->temporary();
        $table->id();
        $table->unsignedBigInteger('owner_id')->nullable();
        $table->string('street')->nullable();
        $table->string('town')->nullable();
    });
    $this->owner = ZzFormOwner::query()->create();
});

it('creates the related record once and changes it afterwards', function (string $relation): void {
    $definition = RelationFormDefinition::make($relation, ['street', 'town']);

    expect(RelationFormSync::persist($this->owner, $definition, ['street' => 'Main 1', 'town' => 'Berlin', 'id' => 99]))->toBeTrue();
    $created = $this->owner->refresh()->{$relation};

    RelationFormSync::persist($this->owner, $definition, ['street' => 'Main 2', 'town' => ' ']);

    expect($created->id)->not->toBe(99)
        ->and(ZzFormAddress::query()->sole())->id->toBe($created->id)->street->toBe('Main 2')->town->toBeNull();
})->with(['of the owner\'s own key' => 'home', 'of a key on the related record' => 'profile']);

it('writes nothing for a form nobody filled in', function (array $data): void {
    expect(RelationFormSync::persist($this->owner, RelationFormDefinition::make('home', ['street', 'town']), $data))->toBeFalse()
        ->and(ZzFormAddress::query()->count())->toBe(0);
})->with([
    'nothing sent' => [[]],
    'blank values' => [['street' => '', 'town' => '  ']],
    'null' => [['street' => null]],
    'an unknown field' => [['unknown' => 'x']],
]);

it('takes only the fields the form shows', function (): void {
    RelationFormSync::persist($this->owner, RelationFormDefinition::make('home', ['street', 'town']), ['street' => 'Main 1', 'town' => 'Berlin'], ['street']);

    expect(ZzFormAddress::query()->sole())->street->toBe('Main 1')->town->toBeNull();
});

it('leaves the decision and the writing to the definition where it names them', function (): void {
    $written = [];
    $definition = RelationFormDefinition::make('home', ['street', 'town'])
        ->persistWhen(fn(array $data): bool => ($data['town'] ?? '') !== '')
        ->persistUsing(function (ZzFormOwner $owner, array $data) use (&$written): void {
            $written[] = [$owner->id, $data];
        });

    expect(RelationFormSync::persist($this->owner, $definition, ['street' => 'Main 1']))->toBeFalse()
        ->and(RelationFormSync::persist($this->owner, $definition, ['town' => 'Berlin']))->toBeTrue()
        ->and($written)->toBe([[$this->owner->id, ['town' => 'Berlin']]])
        ->and(ZzFormAddress::query()->count())->toBe(0);
});

it('refuses a relation to many records without a writer', function (): void {
    RelationFormSync::persist($this->owner, RelationFormDefinition::make('addresses', ['street']), ['street' => 'Main 1']);
})->throws(LogicException::class, 'persistUsing');
