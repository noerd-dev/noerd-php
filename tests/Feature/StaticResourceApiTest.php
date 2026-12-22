<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Noerd\Exceptions\MissingResourceContextException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Lint\StaticResourceCallLinter;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\Answer;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Record;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Services\ResourceContextService;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

/**
 * @param  Closure(): mixed  $work
 */
function zzStaticQueries(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();

    return count(DB::getQueryLog());
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->list = ['channels' => ['screen'], 'columns' => [['field' => 'title', 'label' => 'Title'], ['field' => 'status', 'label' => 'Status']]];
    $this->writeItemList($this->list);
    $this->writeItemDetail([
        'channels' => ['screen'],
        'actions' => [['label' => 'Done', 'action' => 'mark_zz_item_done']],
        'fields' => [['field' => 'title', 'type' => 'text', 'required' => true], ['field' => 'status', 'type' => 'text']],
    ]);

    $this->draft = $this->screenItem('Draft', ['status' => 'open']);
    $this->final = $this->screenItem('Final', ['status' => 'done']);
    $this->foreign = inTenant(NoerdTenant::factory()->create(), fn(): ZzScreenItem => $this->screenItem('Foreign'));
});

describe('reading', function (): void {
    it('finds a record of the tenant and none of another', function (): void {
        expect(ZzScreenItemResource::find($this->draft->id))->toBeInstanceOf(Record::class)
            ->and(ZzScreenItemResource::findOrFail($this->draft->id)->id())->toBe($this->draft->id)
            ->and(ZzScreenItemResource::find($this->foreign->id))->toBeNull()
            ->and(fn() => ZzScreenItemResource::findOrFail($this->foreign->id))->toThrow(ModelNotFoundException::class);
    });

    it('queries by the readable fields of the type, searched like its list', function (): void {
        expect(ZzScreenItemResource::where('status', 'done')->get()->map->id()->all())->toBe([$this->final->id])
            ->and(ZzScreenItemResource::where('title', 'like', 'D%')->first()?->title)->toBe('Draft')
            ->and(ZzScreenItemResource::query()->orderBy('title', 'desc')->get()->map->title->all())->toBe(['Final', 'Draft'])
            ->and(ZzScreenItemResource::search('fin')->count())->toBe(1)
            ->and(ZzScreenItemResource::query()->whereIn('id', [$this->draft->id, $this->foreign->id])->count())->toBe(1)
            ->and(ZzScreenItemResource::query()->limit(1)->get())->toHaveCount(1);
    });

    it('takes null for a filter as the records without a value', function (): void {
        $this->writeItemList([...$this->list, 'filters' => [['field' => 'status', 'type' => 'picklist', 'options' => [['value' => 'open', 'label' => 'Open']]]]]);
        $empty = $this->screenItem('Empty');

        expect(ZzScreenItemResource::where('status', null)->get()->map->id()->all())->toBe([$empty->id])
            ->and(ZzScreenItemResource::where('status', 'open')->get()->map->id()->all())->toBe([$this->draft->id]);
    });

    it('refuses a field the type does not offer', function (): void {
        ZzScreenItemResource::where('tenant_id', 1)->get();
    })->throws(InvalidArgumentException::class);

    it('queries a type that offers only its list, in the shape of the list', function (): void {
        ZzScreenItemResource::$operations = ['list'];

        $records = ZzScreenItemResource::query()->orderBy('title')->get();

        expect($records->map->title->all())->toBe(['Draft', 'Final'])
            ->and($records->first()->toArray())->toHaveKeys(['id', 'title', 'status']);
    });

    it('takes as many queries for twenty records as for one', function (): void {
        foreach (range(1, 18) as $number) {
            $this->screenItem("Item {$number}");
        }

        $queries = fn(int $limit): int => zzStaticQueries(fn() => expect(ZzScreenItemResource::query()->limit($limit)->get())->toHaveCount($limit));
        $queries(1);

        expect($queries(20))->toBe($queries(1))
            ->and($queries(1))->toBeLessThanOrEqual(3);
    });
});

describe('a record', function (): void {
    beforeEach(function (): void {
        $this->record = ZzScreenItemResource::findOrFail($this->draft->id);
    });

    it('reads like an array and like an object', function (): void {
        expect($this->record['title'])->toBe('Draft')
            ->and($this->record->title)->toBe('Draft')
            ->and(isset($this->record['title'], $this->record->title))->toBeTrue()
            ->and(isset($this->record['nothing']))->toBeFalse()
            ->and(isset($this->record->nothing))->toBeFalse()
            ->and($this->record->get('nothing', 'else'))->toBe('else')
            ->and($this->record->toArray())->toHaveKey('version')
            ->and(json_decode((string) json_encode($this->record), true))->toBe($this->record->toArray())
            ->and($this->record->model()->is($this->draft))->toBeTrue();
    });

    it('is written only through update', function (): void {
        expect(function (): void {
            $this->record['title'] = 'Past the rules';
        })->toThrow(LogicException::class)
            ->and(function (): void {
                unset($this->record['title']);
            })->toThrow(LogicException::class);
    });

    it('refuses a change once somebody else changed it, until it is refreshed', function (): void {
        $this->travel(5)->seconds();
        ZzScreenItemResource::findOrFail($this->draft->id)->update(['title' => 'Faster']);

        expect(fn() => $this->record->update(['title' => 'Slower']))->toThrow(ResourceRefusedException::class)
            ->and($this->record->refresh()->title)->toBe('Faster')
            ->and($this->record->update(['title' => 'Slower'])->title)->toBe('Slower');
    });
});

describe('writing', function (): void {
    it('creates, updates and acts through the gateway with the rules of the form', function (): void {
        $record = ZzScreenItemResource::create(['title' => 'New']);

        expect($record->title)->toBe('New')
            ->and(ZzScreenItem::query()->findOrFail($record->id())->tenant_id)->toBe(TenantHelper::requireTenantId())
            ->and($record->update(['status' => 'checked'])->status)->toBe('checked');

        $record->act('mark_zz_item_done');

        expect($record->status)->toBe('done')
            ->and(fn() => ZzScreenItemResource::create(['status' => 'x']))->toThrow(ValidationException::class)
            ->and(fn() => $record->update(['title' => '']))->toThrow(ValidationException::class);
    });

    it('answers a step that removed its record, which keeps its last values', function (): void {
        $record = ZzScreenItemResource::findOrFail($this->draft->id);
        ZzScreenItem::updated(fn(ZzScreenItem $item): ?bool => $item->is($this->draft) ? $item->delete() : null);

        $record->act('mark_zz_item_done');

        expect(ZzScreenItem::query()->find($this->draft->id))->toBeNull()
            ->and($record->title)->toBe('Draft');
    });

    it('answers a change of a person who may not read the record with its id alone', function (): void {
        $record = ZzScreenItemResource::findOrFail($this->draft->id);
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => false);

        expect($record->update(['title' => 'Changed'])->toArray())->toBe(['id' => $this->draft->id])
            ->and($record->act('mark_zz_item_done'))->toBeInstanceOf(Answer::class)
            ->and($this->draft->fresh()->only(['title', 'status']))->toBe(['title' => 'Changed', 'status' => 'done']);
    });

    it('creates a record with a handful of queries', function (): void {
        ZzScreenItemResource::create(['title' => 'Warm']);

        expect(zzStaticQueries(fn() => ZzScreenItemResource::create(['title' => 'Counted'])))->toBeLessThanOrEqual(6);
    });

    it('answers a record the person may create but not read with its id alone', function (): void {
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => false);

        $record = ZzScreenItemResource::create(['title' => 'Unseen']);

        expect($record->toArray())->toBe(['id' => $record->id()])
            ->and(ZzScreenItem::query()->findOrFail($record->id())->title)->toBe('Unseen');
    });
});

describe('the person of a call', function (): void {
    it('may do only what the type offers and what they are permitted', function (): void {
        expect(fn() => ZzScreenItemResource::destroy($this->draft->id))->toThrow(AuthorizationException::class);

        allowOnlyReading();

        expect(ZzScreenItemResource::find($this->draft->id)?->title)->toBe('Draft')
            ->and(fn() => ZzScreenItemResource::create(['title' => 'Nope']))->toThrow(AuthorizationException::class)
            ->and(ZzScreenItem::query()->where('title', 'Nope')->exists())->toBeFalse();
    });

    it('acts on the channel of its context, a nested call past the channels of the screens', function (): void {
        $resourceContextService = app(ResourceContextService::class);

        expect(fn() => $resourceContextService->run(ResourceContext::api(), fn() => ZzScreenItemResource::find($this->draft->id)))->toThrow(AuthorizationException::class)
            ->and($resourceContextService->run(ResourceContext::api()->nested(), fn() => ZzScreenItemResource::find($this->draft->id))?->title)->toBe('Draft');
    });

    it('is required', function (): void {
        Auth::guard('noerd')->logout();

        ZzScreenItemResource::find($this->draft->id);
    })->throws(MissingResourceContextException::class);
});

it('is reported by noerd:lint inside a domain service and inside a resource', function (): void {
    $resources = ResourceNamespace::of(['ZzLintedResource' => ['model' => ZzScreenItem::class, 'list' => 'zzscreen::zz-linted-list']]);
    app(ResourceDirectory::class)->addNamespace($resources);
    $file = (string) (new ReflectionClass("{$resources}\\ZzLintedResource"))->getFileName();
    File::append($file, "// self::create([])\n");
    $services = dirname($file, 2) . '/Services';
    File::ensureDirectoryExists($services);
    File::put("{$services}/ZzItemService.php", "<?php\n// " . str_repeat('ä', 90) . "\nreturn fn(int \$id) => ZzScreenItemResource::find(\$id)\n    ?->title\n;\n");
    ResourceNamespace::load(Str::beforeLast($resources, 'Resources') . 'Services\\', $services);

    $messages = collect(app(StaticResourceCallLinter::class)->lint())
        ->filter(fn(array $issue): bool => str_contains($issue['file'], basename(ResourceNamespace::root())))
        ->mapWithKeys(fn(array $issue): array => [basename($issue['file'], '.php') . ' ' . $issue['location'] => $issue['message']]);

    expect($messages)->toHaveCount(2)
        ->and($messages['ZzItemService line 3'])->toContain('ZzScreenItemResource::find')
        ->and($messages->first(fn(string $message, string $place): bool => str_starts_with($place, 'ZzLintedResource')))->toContain('self::create');
});
