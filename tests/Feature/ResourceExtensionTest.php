<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Resources\Field;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceExtension;
use Noerd\Resources\ResourceExtensionFactory;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNote;
use Noerd\Tests\Support\UsesGatewayNotes;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesGatewayNotes::class);

class ZzGatewayColourExtension extends ResourceExtension
{
    public static bool $applies = true;

    public static ?string $blocker = null;

    public function appliesTo(): bool
    {
        return self::$applies;
    }

    public function fields(): array
    {
        return [Field::enum('custom_attributes.colour', ['red', 'blue'])->nullable()];
    }

    public function deletionBlocker(Model $record): ?string
    {
        return self::$blocker;
    }
}

class ZzGatewayNestedExtension extends ResourceExtension
{
    public function fields(): array
    {
        return [
            Field::list('lines', [Field::reference('note_id', 'zz_note')])->nullable(),
            Field::object('extra', [Field::reference('note_id', 'zz_note')])->nullable(),
        ];
    }
}

/**
 * The length of the title, selected as a subselect.
 */
class ZzGatewayLengthExtension extends ResourceExtension
{
    public function fields(): array
    {
        return [Field::integer('title_length')->readOnly()->sortable()];
    }

    public function query(Builder $query): void
    {
        $query->addSelect(['title_length' => ZzGatewayNote::query()->withoutGlobalScopes()
            ->from('zz_gateway_notes as lengths')
            ->selectRaw('length(lengths.title)')
            ->whereColumn('lengths.id', 'zz_gateway_notes.id')]);
    }

    public function order(Builder $query, string $field, string $direction): bool
    {
        if ($field !== 'title_length') {
            return false;
        }

        $query->orderBy('title_length', $direction)->orderBy('zz_gateway_notes.id');

        return true;
    }

    public function values(Model $record): array
    {
        return ['title_length' => $record->getAttribute('title_length') === null ? null : (int) $record->getAttribute('title_length')];
    }
}

/**
 * Extends the notes alone, asked for every type.
 */
class ZzGatewayEveryTypeFactory implements ResourceExtensionFactory
{
    /** @var list<string> */
    public static array $asked = [];

    public function extensionFor(Resource $resource): ?ResourceExtension
    {
        self::$asked[] = $resource->key();

        return $resource->modelClass() === ZzGatewayNote::class ? new ZzGatewayLengthExtension() : null;
    }
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZGATE');
    $this->registry = app(ResourceRegistry::class);
    $this->colour = [['field' => 'custom_attributes.colour', 'type' => 'text']];
    $this->length = [['field' => 'title_length', 'type' => 'number', 'readOnly' => true]];
});

afterEach(function (): void {
    ZzGatewayColourExtension::$applies = true;
    ZzGatewayColourExtension::$blocker = null;
    ZzGatewayEveryTypeFactory::$asked = [];
});

describe('the fields of an extension', function (): void {
    it('are validated, written and read with those of the type', function (): void {
        $this->registry->extend('zz_note', ZzGatewayColourExtension::class);
        $context = $this->noteContext($this->noteForm(further: $this->colour));

        expect(fn() => $this->gateway->create('zz_note', $context, ['title' => 'First', 'custom_attributes' => ['colour' => 'green']]))
            ->toThrow(function (ValidationException $exception): void {
                expect(array_keys($exception->errors()))->toBe(['custom_attributes.colour']);
            });

        $note = $this->gateway->create('zz_note', $context, ['title' => 'First', 'custom_attributes' => ['colour' => 'red']]);
        $note->update(['custom_attributes' => ['colour' => 'red', 'kept' => 'yes']]);
        $this->gateway->update('zz_note', $context, $note->id, ['custom_attributes' => ['colour' => 'blue']]);

        expect($note->refresh()->custom_attributes)->toEqual(['colour' => 'blue', 'kept' => 'yes'])
            ->and($this->gateway->read('zz_note', $context, $note->id)['custom_attributes'])->toMatchArray(['colour' => 'blue']);
    });

    it('hold no rule in a tenant it does not apply to', function (): void {
        $this->registry->extend('zz_note', ZzGatewayColourExtension::class);
        ZzGatewayColourExtension::$applies = false;

        $note = $this->gateway->create('zz_note', $this->noteContext($this->noteForm(further: $this->colour)), ['title' => 'First', 'custom_attributes' => ['colour' => 'green']]);

        expect($note->custom_attributes)->toBe(['colour' => 'green']);
    });

    it('may be computed, and are then sorted by', function (): void {
        $this->registry->extend('zz_note', ZzGatewayLengthExtension::class);
        $this->writeNoteList(['title', 'title_length']);

        foreach (['Longest title', 'Mid', 'Medium one'] as $title) {
            ZzGatewayNote::create(['title' => $title]);
        }

        $rows = $this->gateway->rows('zz_note', $this->noteContext(), ['sort' => 'title_length', 'direction' => 'asc'])->items();

        expect(array_column($rows, 'title_length', 'title'))->toBe(['Mid' => 3, 'Medium one' => 10, 'Longest title' => 13]);
    });

    it('refuse a reference inside a list or an object to a record of another tenant', function (string $field, Closure $value): void {
        $this->registry->extend('zz_note', ZzGatewayNestedExtension::class);
        $context = $this->noteContext($this->noteForm(further: [['field' => 'lines', 'type' => 'zzLines'], ['field' => 'extra', 'type' => 'zzExtra']]));

        expect(fn() => $this->gateway->create('zz_note', $context, ['title' => 'Child', ...$value($this->foreignNote()->id)]))
            ->toThrow(function (ValidationException $exception) use ($field): void {
                expect(array_keys($exception->errors()))->toBe([$field]);
            });
    })->with([
        'a list' => ['lines.0.note_id', fn(int $id): array => ['lines' => [['note_id' => $id]]]],
        'an object' => ['extra.note_id', fn(int $id): array => ['extra' => ['note_id' => $id]]],
    ]);
});

it('keeps a record it names a reason for', function (): void {
    $this->registry->extend('zz_note', ZzGatewayColourExtension::class);
    $note = ZzGatewayNote::create(['title' => 'First']);
    ZzGatewayColourExtension::$blocker = 'An order names the note.';

    expect(fn() => $this->gateway->delete('zz_note', $this->noteContext(), $note->id))->toThrow(ResourceRefusedException::class, 'An order names the note.')
        ->and(ZzGatewayNote::query()->count())->toBe(1);

    ZzGatewayColourExtension::$blocker = null;
    $this->gateway->delete('zz_note', $this->noteContext(), $note->id);

    expect(ZzGatewayNote::query()->count())->toBe(0);
});

it('costs a second query of the record only while it changes the query', function (string $extension, int $expected): void {
    $this->registry->extend('zz_note', $extension);
    $note = ZzGatewayNote::create(['title' => 'Mid']);
    SchemaColumnCache::columns('zz_gateway_notes');
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads += (int) (str_starts_with(mb_strtolower($query->sql), 'select') && str_contains($query->sql, 'zz_gateway_notes'));
    });

    $this->gateway->read('zz_note', $this->noteContext(), $note->id);

    expect($reads)->toBe($expected);
})->with([
    'fields alone' => [ZzGatewayColourExtension::class, 1],
    'a subselect' => [ZzGatewayLengthExtension::class, 2],
]);

describe('a factory for every type', function (): void {
    it('extends each type with its answer, asked once per type', function (): void {
        $this->registry->extend(ResourceRegistry::EVERY, ZzGatewayEveryTypeFactory::class);
        $note = ZzGatewayNote::create(['title' => 'Four']);
        $context = $this->noteContext($this->noteForm(further: $this->length));
        $extended = array_filter(array_keys($this->registry->all()), fn(string $type): bool => $this->registry->allExtensionsOf($type) !== []);

        expect($this->gateway->read('zz_note', $context, $note->id))->toMatchArray(['title' => 'Four', 'title_length' => 4])
            ->and($this->gateway->read('zz_note', $context, $note->id)['title_length'])->toBe(4)
            ->and(array_values($extended))->toBe(['zz_note'])
            ->and(array_count_values(ZzGatewayEveryTypeFactory::$asked)['zz_note'])->toBe(1);
    });

    it('is a factory, never an extension itself', function (): void {
        $this->registry->extend(ResourceRegistry::EVERY, ZzGatewayColourExtension::class);
    })->throws(InvalidArgumentException::class);
});
