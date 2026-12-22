<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Data\RelationFormDefinition;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Gateway\DialogInput;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\RelationTitlesService;
use Noerd\Tests\TestCase;
use Noerd\Traits\BelongsToTenant;

uses(TestCase::class, RefreshDatabase::class);

class ZzRuleThing extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_rule_things';

    protected $guarded = [];

    protected $casts = ['settings' => 'array', 'texts' => 'array', 'custom_attributes' => 'array'];

    public function other(): BelongsTo
    {
        return $this->belongsTo(self::class, 'other_id');
    }
}

/**
 * The same rows, as a type no resource serves.
 */
class ZzRuleLooseThing extends ZzRuleThing {}

class ZzRuleThingResource extends ModelResource
{
    protected string|false|null $listYaml = 'zzrule::zz-rule-things-list';

    protected string|false|null $detailYaml = 'zzrule::zz-rule-thing-detail';

    public static function model(): string
    {
        return ZzRuleThing::class;
    }
}

class ZzRuleFormResource extends ZzRuleThingResource
{
    public function relationForms(): array
    {
        return ['other' => RelationFormDefinition::make('other', ['title'])];
    }
}

/**
 * @param  array<string, mixed>  $contract
 * @param  class-string<ZzRuleThingResource>  $resource
 */
function zzDefineRuleThing(array $contract = [], string $resource = ZzRuleThingResource::class): void
{
    app(ResourceRegistry::class)->register($resource, 'zz_rule_thing', ['plural' => 'zz_rule_things', 'label' => 'thing', 'channels' => ['api', 'mcp', 'agent'], ...$contract]);
}

/**
 * @param  list<array<string, mixed>>  $fields
 * @param  array<string, mixed>  $config
 */
function zzRuleForm(array $fields, array $config = []): void
{
    writeScreenYaml('zzrule::zz-rule-thing-detail', ['fields' => $fields, ...$config], 'detail');
    StaticConfigHelper::flushRuntimeCaches();
}

/**
 * @param  array<string, mixed>  $config
 */
function zzRuleList(array $config = []): void
{
    writeScreenYaml('zzrule::zz-rule-things-list', ['columns' => [['field' => 'title', 'label' => 'Title']], ...$config]);
    StaticConfigHelper::flushRuntimeCaches();
}

/**
 * @param  class-string<Model>  $modelClass
 */
function zzRuleRelation(string $modelClass = ZzRuleThing::class): void
{
    app(RelationFieldRegistryService::class)->register('zzRuleRelation', new RelationFieldDefinition('noerd.apps', modelClass: $modelClass));
}

function zzForeignRuleThing(): ZzRuleThing
{
    return inTenant(NoerdTenant::factory()->create(), fn(): ZzRuleThing => ZzRuleThing::create(['title' => 'Foreign']));
}

function zzRuleContext(string $channel = ResourceContext::API): ResourceContext
{
    return new ResourceContext(TenantHelper::requireTenantId(), $channel, user: NoerdAuth::user());
}

/**
 * The fields a call is refused for.
 *
 * @return list<string>
 */
function zzRuleErrors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return array_keys($exception->errors());
    }

    return [];
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZRULE');

    Schema::create('zz_rule_things', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->unsignedBigInteger('other_id')->nullable();
        $table->string('title')->nullable();
        $table->string('kind')->nullable();
        $table->text('body')->nullable();
        $table->json('texts')->nullable();
        $table->json('settings')->nullable();
        $table->json('custom_attributes')->nullable();
        $table->timestamps();
    });

    zzRuleList();
    zzDefineRuleThing();
    $this->gateway = app(ResourceGateway::class);
});

afterEach(function (): void {
    Schema::dropIfExists('zz_rule_things');
    File::deleteDirectory(appConfigsPath('zzrule'));
    StaticConfigHelper::flushRuntimeCaches();
});

dataset('machines', [ResourceContext::API, ResourceContext::MCP, ResourceContext::AGENT]);

dataset('channels', [ResourceContext::SCREEN, ResourceContext::API, ResourceContext::MCP, ResourceContext::AGENT]);

describe('a JSON column the form shows in part', function (): void {
    beforeEach(function (): void {
        zzRuleForm([
            ['field' => 'title', 'type' => 'text'],
            ['field' => 'settings.color', 'type' => 'select', 'options' => ['red', 'blue']],
            ['field' => 'settings.limits.day', 'type' => 'number', 'max' => 10],
        ]);
        $this->thing = ZzRuleThing::create(['title' => 'A', 'settings' => ['color' => 'red', 'limits' => ['day' => 1, 'night' => 2], 'internal' => 'x']]);
    });

    it('keeps the keys that were not sent', function (string $channel): void {
        $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $this->thing->id, ['settings' => ['color' => 'blue']]);

        expect($this->thing->fresh()->settings)->toEqual(['color' => 'blue', 'limits' => ['day' => 1, 'night' => 2], 'internal' => 'x']);
    })->with('channels');

    it('checks the rules of each key', function (string $channel): void {
        expect(fn() => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $this->thing->id, ['settings' => ['color' => 'green']]))
            ->toThrow(ValidationException::class)
            ->and(fn() => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $this->thing->id, ['settings' => ['limits' => ['day' => 11]]]))
            ->toThrow(ValidationException::class);
    })->with('channels');

    it('writes no key the form does not show', function (): void {
        $context = zzRuleContext(ResourceContext::SCREEN);
        $this->gateway->update('zz_rule_thing', $context, $this->thing->id, ['settings' => ['internal' => 'y', 'limits' => ['night' => 9]]]);
        $this->gateway->update('zz_rule_thing', $context, $this->thing->id, ['settings' => null]);
        $created = $this->gateway->create('zz_rule_thing', $context, ['settings' => ['color' => 'red', 'internal' => 'y']]);

        expect($this->thing->fresh()->settings)->toEqual(['color' => 'red', 'limits' => ['day' => 1, 'night' => 2], 'internal' => 'x'])
            ->and($created->fresh()->settings)->toEqual(['color' => 'red']);
    });

    it('names a key the form does not show to a program', function (string $channel): void {
        $write = fn(array $settings) => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $this->thing->id, ['settings' => $settings]);

        expect(zzRuleErrors(fn() => $write(['color' => 'blue', 'internal' => 'y', 'limits' => ['night' => 9]])))->toBe(['settings.internal', 'settings.limits.night'])
            ->and($this->thing->fresh()->settings['color'])->toBe('red');
    })->with('machines');

    it('is replaced by a form that shows it whole', function (): void {
        zzRuleForm([['field' => 'settings', 'type' => 'json']]);
        $this->gateway->update('zz_rule_thing', zzRuleContext(ResourceContext::SCREEN), $this->thing->id, ['settings' => ['other' => 1]]);

        expect($this->thing->fresh()->settings)->toEqual(['other' => 1]);
    });
});

describe('a field the form does not write', function (): void {
    beforeEach(function (): void {
        zzRuleForm([['field' => 'title', 'type' => 'text'], ['field' => 'created_at', 'type' => 'datetime']]);
        $this->thing = ZzRuleThing::create(['title' => 'A', 'kind' => 'draft']);
    });

    it('is refused by name for a program, whether it is hidden or does not exist, and nothing is written', function (string $channel): void {
        $write = fn(array $data): Closure => fn() => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $this->thing->id, ['title' => 'B', ...$data]);

        expect(zzRuleErrors($write(['kind' => 'x', 'nowhere' => 'x'])))->toBe(['kind', 'nowhere'])
            ->and(zzRuleErrors(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => 'B', 'kind' => 'x'])))->toBe(['kind'])
            ->and($write(['kind' => 'x']))->toThrow(ValidationException::class, 'Unknown name: kind. Allowed: title.')
            ->and($write(['nowhere' => 'x']))->toThrow(ValidationException::class, 'Unknown name: nowhere. Allowed: title.')
            ->and(zzRuleErrors($write(['created_at' => '2000-01-01T00:00:00+00:00'])))->toBe(['created_at'])
            ->and(ZzRuleThing::query()->pluck('title')->all())->toBe(['A']);
    })->with('machines');

    it('is left out for a screen and for code inside a call', function (ResourceContext $context): void {
        $this->gateway->update('zz_rule_thing', $context, $this->thing->id, ['title' => 'B', 'kind' => 'x', 'nowhere' => 'x']);

        expect($this->thing->fresh()->only(['title', 'kind']))->toBe(['title' => 'B', 'kind' => 'draft']);
    })->with([
        'a screen' => fn() => zzRuleContext(ResourceContext::SCREEN),
        'code inside a call' => fn() => zzRuleContext(ResourceContext::MCP)->nested(),
    ]);

    it('may travel back as it was read', function (string $channel): void {
        $read = $this->gateway->read('zz_rule_thing', zzRuleContext($channel), $this->thing->id);
        $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $this->thing->id, [...json_decode((string) json_encode($read), true), 'title' => 'B']);

        expect($read)->toHaveKeys(['id', 'version', 'created_at'])
            ->and($this->thing->fresh()->title)->toBe('B');
    })->with('machines');
});

it('changes and deletes nothing through a read-only form', function (string $channel): void {
    zzRuleForm([['field' => 'title', 'type' => 'text']], ['readOnly' => true]);
    $thing = ZzRuleThing::create(['title' => 'A']);

    expect(fn() => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['title' => 'B']))->toThrow(AuthorizationException::class)
        ->and(fn() => $this->gateway->delete('zz_rule_thing', zzRuleContext($channel), $thing->id))->toThrow(AuthorizationException::class)
        ->and(ZzRuleThing::query()->pluck('title')->all())->toBe(['A']);
})->with('channels');

describe('a field a condition hides', function (): void {
    beforeEach(fn() => zzRuleForm([
        ['field' => 'title', 'type' => 'text'],
        ['field' => 'body', 'type' => 'richText', 'required' => true, 'showIf' => 'title'],
        ['field' => 'kind', 'type' => 'select', 'options' => ['a', 'b'], 'showIf' => 'title'],
    ]));

    it('is checked and cleaned like a shown one, but not required', function (string $channel): void {
        $thing = $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['body' => '<p>Hi<script>alert(1)</script></p>']);

        expect($thing->body)->not->toContain('script')
            ->and(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['kind' => 'c']))->toThrow(ValidationException::class)
            ->and(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => 'A']))->toThrow(ValidationException::class);
    })->with('channels');

    it('is required once the boolean condition it depends on holds', function (string $channel): void {
        zzRuleForm([
            ['field' => 'title', 'type' => 'text'],
            ['field' => 'body', 'type' => 'text', 'required' => true, 'showIf' => ['field' => 'title', 'value' => true]],
        ]);

        expect(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => 'A']))->toThrow(ValidationException::class)
            ->and($this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => ''])->body)->toBeNull();
    })->with('channels');

    it('gives way to the shown variant of the same field', function (): void {
        zzRuleForm([
            ['field' => 'title', 'type' => 'text'],
            ['field' => 'kind', 'type' => 'select', 'options' => ['a'], 'showIf' => 'title'],
            ['field' => 'kind', 'type' => 'select', 'options' => ['b'], 'showIfNot' => 'title'],
        ]);

        expect($this->gateway->create('zz_rule_thing', zzRuleContext(ResourceContext::SCREEN), ['kind' => 'b'])->kind)->toBe('b')
            ->and($this->gateway->create('zz_rule_thing', zzRuleContext(ResourceContext::SCREEN), ['title' => 'A', 'kind' => 'a'])->kind)->toBe('a');
    });
});

describe('a field only a condition reads', function (): void {
    beforeEach(fn() => zzRuleForm([['field' => 'title', 'type' => 'text']], ['actions' => [
        ['label' => 'Approve', 'url' => 'https://zz.test', 'showIf' => ['field' => 'kind', 'value' => 'draft']],
        ['label' => 'Limit', 'url' => 'https://zz.test', 'showIfNot' => 'settings.mode'],
    ]]));

    it('is read, but neither created nor changed', function (string $channel): void {
        $thing = ZzRuleThing::create(['title' => 'A', 'kind' => 'draft']);

        expect(fn() => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['kind' => 'approved']))->toThrow(ValidationException::class, 'cannot be changed')
            ->and(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => 'B', 'kind' => 'approved']))->toThrow(ValidationException::class, 'cannot be changed')
            ->and(ZzRuleThing::query()->pluck('kind')->all())->toBe(['draft'])
            ->and($this->gateway->read('zz_rule_thing', zzRuleContext($channel), $thing->id))->toHaveKey('kind', 'draft');
    })->with('channels');

    it('leaves the JSON column around it alone', function (string $channel): void {
        $stored = ['mode' => 'fixed', 'internal' => 'x'];
        $thing = ZzRuleThing::create(['title' => 'A', 'settings' => $stored]);
        $update = fn(array $settings) => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['settings' => $settings]);

        expect(fn() => $update(['mode' => 'open']))->toThrow(ValidationException::class, 'cannot be changed');

        $update(['mode' => 'fixed']);

        expect($thing->fresh()->settings)->toEqual($stored);
    })->with('channels');

    it('hides the other keys of its JSON column, and tells a program so', function (string $channel): void {
        $stored = ['mode' => 'fixed', 'internal' => 'x'];
        $thing = ZzRuleThing::create(['title' => 'A', 'settings' => $stored]);
        $machine = zzRuleContext($channel)->isMachine();
        $update = fn() => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['settings' => ['internal' => 'y']]);

        expect(zzRuleErrors($update))->toBe($machine ? ['settings.internal'] : [])
            ->and($thing->fresh()->settings)->toEqual($stored);
    })->with('channels');

    it('may be sent back unchanged with what was read', function (string $channel): void {
        $thing = ZzRuleThing::create(['title' => 'A', 'kind' => 'draft', 'settings' => ['mode' => 'fixed', 'internal' => 'x']]);
        $read = $this->gateway->read('zz_rule_thing', zzRuleContext($channel), $thing->id);

        $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, [...$read, 'title' => 'B']);

        expect($thing->fresh()->only(['title', 'kind', 'settings']))->toEqual(['title' => 'B', 'kind' => 'draft', 'settings' => ['mode' => 'fixed', 'internal' => 'x']]);
    })->with('channels');

    it('is described as read-only', function (): void {
        $fields = collect($this->gateway->schema('zz_rule_thing', zzRuleContext())['fields'])->keyBy('name');

        expect($fields['kind'])->toHaveKey('read_only', true)
            ->and($fields['settings.mode'])->toHaveKey('read_only', true)
            ->and($fields)->not->toHaveKey('settings')
            ->and($fields['title'])->not->toHaveKey('read_only');
    });

    it('is written by a form that shows it or the JSON column around it', function (string $channel): void {
        zzRuleForm([
            ['field' => 'kind', 'type' => 'text'],
            ['field' => 'settings', 'type' => 'json'],
        ], ['actions' => [
            ['label' => 'Approve', 'url' => 'https://zz.test', 'showIf' => 'kind'],
            ['label' => 'Limit', 'url' => 'https://zz.test', 'showIf' => 'settings.mode'],
        ]]);
        $thing = ZzRuleThing::create(['kind' => 'draft', 'settings' => ['mode' => 'fixed']]);

        $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['kind' => 'approved', 'settings' => ['mode' => 'open']]);

        expect($thing->fresh()->only(['kind', 'settings']))->toEqual(['kind' => 'approved', 'settings' => ['mode' => 'open']]);
    })->with('channels');

    it('does not lock the keys a form shows of a JSON column the condition reads whole', function (string $channel): void {
        zzRuleForm([['field' => 'settings.color', 'type' => 'text', 'showIf' => 'settings']]);
        $thing = ZzRuleThing::create(['settings' => ['color' => 'red', 'internal' => 'x']]);

        $update = fn(array $settings) => $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['settings' => $settings]);

        $update(['color' => 'blue', 'internal' => 'x']);

        expect(zzRuleErrors(fn() => $update(['color' => 'blue', 'internal' => 'y'])))->toBe(zzRuleContext($channel)->isMachine() ? ['settings.internal'] : [])
            ->and($thing->fresh()->settings)->toEqual(['color' => 'blue', 'internal' => 'x']);
    })->with('channels');

    it('is written with a new record while it is its scope', function (string $channel): void {
        zzRuleForm([['field' => 'title', 'type' => 'text', 'showIf' => 'other_id']], ['scopes' => ['other_id']]);

        expect($this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => 'A', 'other_id' => 7])->other_id)->toEqual(7);
    })->with('channels');
});

it('cleans every language of a translated rich text', function (string $channel): void {
    zzRuleForm([['field' => 'texts', 'type' => 'translatableRichText']]);
    $thing = $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['texts' => ['de' => '<p onclick="x()">Hallo</p>', 'en' => '<script>x()</script><b>Hi</b>']]);

    expect(json_encode($thing->texts))->not->toContain('onclick')->not->toContain('script')->toContain('Hallo')->toContain('Hi');
})->with('channels');

describe('a relation field without a foreign key', function (): void {
    beforeEach(function (): void {
        zzRuleRelation();
        zzRuleForm([['field' => 'title', 'type' => 'text'], ['field' => 'other_id', 'type' => 'zzRuleRelation']]);
    });

    it('takes a record of the tenant alone', function (string $channel): void {
        $own = ZzRuleThing::create(['title' => 'Own']);
        $foreign = zzForeignRuleThing();

        expect($this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['other_id' => $own->id])->other_id)->toEqual($own->id)
            ->and(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['other_id' => $foreign->id]))->toThrow(ValidationException::class)
            ->and(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['other_id' => 99999]))->toThrow(ValidationException::class);
    })->with('channels');

    it('keeps a stored value whose record is gone', function (): void {
        $thing = ZzRuleThing::create(['title' => 'A', 'other_id' => 99999]);
        $this->gateway->update('zz_rule_thing', zzRuleContext(ResourceContext::SCREEN), $thing->id, ['title' => 'B', 'other_id' => 99999]);

        expect($thing->fresh()->title)->toBe('B');
    });
});

it('refuses a foreign record in a relation field of the custom attributes', function (string $channel): void {
    zzRuleRelation();
    zzRuleForm([['field' => 'custom_attributes.other', 'type' => 'zzRuleRelation']]);
    $own = ZzRuleThing::create(['title' => 'Own']);
    $foreign = zzForeignRuleThing();

    expect($this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['custom_attributes' => ['other' => $own->id]])->custom_attributes)->toEqual(['other' => $own->id])
        ->and(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['custom_attributes' => ['other' => $foreign->id]]))->toThrow(ValidationException::class);
})->with('channels');

it('refuses a record of another tenant in a relation field of a dialog', function (string $channel, string $modelClass): void {
    zzRuleRelation($modelClass);
    writeScreenYaml('zzrule::zz-pick-other-dialog', ['fields' => [['field' => 'other_id', 'type' => 'zzRuleRelation']]], 'dialog');
    StaticConfigHelper::flushRuntimeCaches();
    $own = ZzRuleThing::create(['title' => 'Own']);
    $foreign = zzForeignRuleThing();
    $dialogInput = app(DialogInput::class);

    expect($dialogInput->validated('zzrule::zz-pick-other-dialog', zzRuleContext($channel), [], ['other_id' => $own->id]))->toEqual(['other_id' => $own->id])
        ->and(fn() => $dialogInput->validated('zzrule::zz-pick-other-dialog', zzRuleContext($channel), [], ['other_id' => $foreign->id]))->toThrow(ValidationException::class);
})->with([ResourceContext::SCREEN, ResourceContext::MCP, ResourceContext::AGENT])->with([
    'a type of a resource' => ZzRuleThing::class,
    'a type no resource serves' => ZzRuleLooseThing::class,
]);

it('names only the members of the tenant in a relation to an account', function (): void {
    $definition = new RelationFieldDefinition('noerd.apps', modelClass: NoerdUser::class, titleResolver: fn(NoerdUser $user): string => $user->name, recordFields: ['email']);
    app(RelationFieldRegistryService::class)->register('zzRuleRelation', $definition);
    zzRuleForm([['field' => 'other_id', 'type' => 'zzRuleRelation']]);
    $stranger = NoerdUser::factory()->create(['name' => 'Eve']);

    expect($this->gateway->create('zz_rule_thing', zzRuleContext(), ['other_id' => NoerdAuth::id()])->other_id)->toEqual(NoerdAuth::id())
        ->and(fn() => $this->gateway->create('zz_rule_thing', zzRuleContext(), ['other_id' => $stranger->id]))->toThrow(ValidationException::class)
        ->and(app(RelationTitlesService::class)->forValue($definition, $stranger->id))->toBe(['title' => '', 'record' => null]);
});

describe('a polymorphic relation field', function (): void {
    beforeEach(function (): void {
        zzRuleRelation();
        $relationFieldRegistryService = app(RelationFieldRegistryService::class);
        $relationFieldRegistryService->register('zzPersonRelation', new RelationFieldDefinition('noerd.apps', modelClass: NoerdUser::class));
        $relationFieldRegistryService->registerPolymorphic('zzAnyRelation', ['zzRuleRelation', 'zzPersonRelation']);
        zzRuleForm([['field' => 'title', 'type' => 'text'], ['field' => 'kind', 'type' => 'text', 'show' => false], ['field' => 'other_id', 'type' => 'zzAnyRelation', 'typeField' => 'kind']]);
        $this->own = ZzRuleThing::create(['title' => 'Own']);
    });

    it('takes a record of the chosen type alone', function (string $channel): void {
        $foreign = zzForeignRuleThing();
        $create = fn(array $data): Model => $this->gateway->create('zz_rule_thing', zzRuleContext($channel), $data);

        expect($create(['kind' => 'zzRuleRelation', 'other_id' => $this->own->id])->other_id)->toEqual($this->own->id)
            ->and(fn() => $create(['kind' => 'zzRuleRelation', 'other_id' => $foreign->id]))->toThrow(ValidationException::class)
            ->and(fn() => $create(['kind' => 'zzUnknownRelation', 'other_id' => $this->own->id]))->toThrow(ValidationException::class)
            ->and(fn() => $create(['other_id' => $this->own->id]))->toThrow(ValidationException::class);
    })->with('channels');

    it('checks the stored id when only the type changes', function (): void {
        $thing = ZzRuleThing::create(['kind' => 'zzRuleRelation', 'other_id' => 99999]);
        $update = fn(array $data): Model => $this->gateway->update('zz_rule_thing', zzRuleContext(), $thing->id, $data);

        expect(fn() => $update(['kind' => 'zzPersonRelation']))->toThrow(ValidationException::class)
            ->and($update(['title' => 'B', 'kind' => 'zzRuleRelation', 'other_id' => 99999])->title)->toBe('B');
    });
});

it('leaves the related record alone when its form is sent as null', function (string $channel): void {
    zzDefineRuleThing(resource: ZzRuleFormResource::class);
    zzRuleForm([['field' => 'title', 'type' => 'text'], ['field' => 'other.title', 'type' => 'text']]);
    $other = ZzRuleThing::create(['title' => 'Other']);
    $thing = $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => 'A', 'other' => null]);
    $thing->update(['other_id' => $other->id]);
    $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['title' => 'B', 'other' => null]);

    expect($thing->fresh()->title)->toBe('B')
        ->and($thing->fresh()->other_id)->toEqual($other->id)
        ->and($other->fresh()->title)->toBe('Other');
})->with('channels');

it('keeps the unsent keys of a JSON column whose keys are declared as fields', function (string $channel): void {
    zzDefineRuleThing(['fields' => array_fill_keys(['title', 'settings.color', 'settings.1'], ['type' => 'string', 'nullable' => true])]);
    zzRuleForm([['field' => 'title', 'type' => 'text'], ['field' => 'settings.color', 'type' => 'text'], ['field' => 'settings.1', 'type' => 'text']]);
    $thing = ZzRuleThing::create(['title' => 'A', 'settings' => ['color' => 'red', '1' => 'x', 'internal' => 'y']]);
    $this->gateway->update('zz_rule_thing', zzRuleContext($channel), $thing->id, ['settings' => ['color' => 'blue']]);

    expect($thing->fresh()->settings)->toEqual(['color' => 'blue', '1' => 'x', 'internal' => 'y']);
})->with('channels');

describe('the date and year filters of a list', function (): void {
    beforeEach(function (): void {
        zzDefineRuleThing(['filterable' => ['created_at']]);
        $this->travelTo('2026-06-15');
        ZzRuleThing::create(['title' => 'New']);
        ZzRuleThing::create(['title' => 'Old'])->forceFill(['created_at' => '2025-03-01'])->save();
    });

    it('narrow a timestamp on every channel', function (string $type, string $value, array $expected): void {
        zzRuleList(['filters' => [['field' => 'created_at', 'label' => 'Created', 'type' => $type]]]);
        $titles = fn(string $channel): array => $this->gateway->list('zz_rule_thing', zzRuleContext($channel), ['filters' => ['created_at' => $value]])->pluck('title')->all();

        expect($titles(ResourceContext::SCREEN))->toBe($expected)
            ->and($titles(ResourceContext::API))->toBe($expected)
            ->and($titles(ResourceContext::MCP))->toBe($expected);
    })->with([
        'a day' => ['dateFrom', '2026-01-01', ['New']],
        'a period' => ['dateFrom', 'this_month', ['New']],
        'until a day' => ['dateUntil', '2025-03-01', ['Old']],
        'a year' => ['years', '2025', ['Old']],
    ]);

    it('refuse what is neither a day nor a period', function (): void {
        zzRuleList(['filters' => [['field' => 'created_at', 'label' => 'Created', 'type' => 'dateFrom']]]);

        $this->gateway->list('zz_rule_thing', zzRuleContext(), ['filters' => ['created_at' => 'next_century']]);
    })->throws(ValidationException::class);
});

it('answers a written record with the fields of its form alone while the type is never read', function (string $channel): void {
    zzRuleForm([['field' => 'title', 'type' => 'text']]);
    zzDefineRuleThing(['operations' => ['list', 'create']]);
    $thing = $this->gateway->create('zz_rule_thing', zzRuleContext($channel), ['title' => 'A']);
    $thing->forceFill(['kind' => 'internal'])->save();

    expect($this->gateway->written('zz_rule_thing', zzRuleContext($channel), $thing))
        ->toHaveKey('title', 'A')
        ->not->toHaveKey('kind');
})->with('channels');
