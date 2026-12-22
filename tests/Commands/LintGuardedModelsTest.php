<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Noerd\Lint\ConfigLinter;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\LinterRegistryService;
use Noerd\Tests\TestCase;
use Noerd\Traits\BelongsToTenant;

uses(TestCase::class, RefreshDatabase::class);

class ZzFillableThing extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_guarded_things';

    protected $fillable = ['title'];
}

class ZzGuardedThing extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_guarded_things';

    protected $guarded = ['id'];
}

class ZzFillableThingResource extends ModelResource
{
    protected string|false|null $listYaml = 'zzguarded::zz-guarded-things-list';

    public static function model(): string
    {
        return ZzFillableThing::class;
    }
}

class ZzGuardedThingResource extends ZzFillableThingResource
{
    public static function model(): string
    {
        return ZzGuardedThing::class;
    }
}

/**
 * @return list<array{file: string, location: string, severity: string, message: string}>
 */
function zzGuardedIssues(): array
{
    return array_values(array_filter(
        app(LinterRegistryService::class)->lint(),
        fn(array $issue): bool => str_contains($issue['message'], 'zz_guarded_thing'),
    ));
}

beforeEach(function (): void {
    writeScreenYaml('zzguarded::zz-guarded-things-list');
    Schema::create('zz_guarded_things', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->string('title');
    });
});

afterEach(function (): void {
    app(ResourceRegistry::class)->forget('zz_guarded_thing');
    File::deleteDirectory(appConfigsPath('zzguarded'));
    Schema::dropIfExists('zz_guarded_things');
});

it('reports the model of a resource that lists $fillable as an error', function (): void {
    app(ResourceRegistry::class)->register(ZzFillableThingResource::class, 'zz_guarded_thing', ['plural' => 'zz_guarded_things', 'label' => 'thing']);

    $issues = zzGuardedIssues();

    expect($issues)->toHaveCount(1)
        ->and($issues[0])->toMatchArray(['severity' => ConfigLinter::ERROR, 'location' => '$fillable'])
        ->and($issues[0]['message'])->toContain(ZzFillableThing::class);
});

it('accepts a model that guards only what it names', function (): void {
    app(ResourceRegistry::class)->register(ZzGuardedThingResource::class, 'zz_guarded_thing', ['plural' => 'zz_guarded_things', 'label' => 'thing']);

    expect(zzGuardedIssues())->toBe([]);
});
