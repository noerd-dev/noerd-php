<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Noerd\Contracts\CustomAttributeDefinitionsContract;
use Noerd\Data\CustomAttributeField;
use Noerd\Enums\Profile;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNote;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNoteResource;
use Noerd\Tests\Support\UsesGatewayNotes;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesGatewayNotes::class);

beforeEach(function (): void {
    $this->tenantId = actingAsNoerdUserForApp('ZZGATE')->selected_tenant_id;
});

describe('writing', function (): void {
    it('creates a record in the tenant of the call', function (): void {
        $note = $this->gateway->create('zz_note', $this->noteContext(), ['title' => 'First', 'email' => 'a@example.test']);

        expect($note->exists)->toBeTrue()
            ->and($note->tenant_id)->toBe($this->tenantId)
            ->and($note->title)->toBe('First');
    });

    it('writes neither the tenant nor the key a call sends', function (array $forged): void {
        $note = $this->gateway->create('zz_note', $this->noteContext(channel: ResourceContext::SCREEN), ['title' => 'First', ...$forged]);

        expect($note->tenant_id)->toBe($this->tenantId)
            ->and($note->id)->not->toBe(777)
            ->and(fn() => $this->gateway->create('zz_note', $this->noteContext(), ['title' => 'First', ...$forged]))->toThrow(ValidationException::class);
    })->with(['tenant' => [['tenant_id' => 999]], 'key' => [['id' => 777]]]);

    it('changes only the fields an update sends, an empty text to no value', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First', 'email' => 'a@example.test', 'status' => 'open']);

        $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['status' => 'done']);

        expect($note->refresh()->only(['title', 'email', 'status']))->toBe(['title' => 'First', 'email' => 'a@example.test', 'status' => 'done']);

        $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['email' => '']);

        expect($note->refresh()->email)->toBeNull();
    });

    it('stores rich text without markup that runs, on create and on update', function (): void {
        $context = $this->noteContext($this->noteForm(['title' => ['type' => 'richText']]));

        $note = $this->gateway->create('zz_note', $context, ['title' => '<p onclick="x()">a</p><script>x()</script>']);

        expect($note->title)->toBe('<p>a</p>');

        $this->gateway->update('zz_note', $context, $note->id, ['title' => '<p>b<img src="x" onerror="x()"></p>']);

        expect($note->refresh()->title)->toBe('<p>b<img src="x"></p>');
    });

    it('runs a dialog with the fields of its YAML, never on the REST API', function (): void {
        writeScreenYaml('zzgateway::close-zz-note-dialog', ['fields' => [['field' => 'reason', 'type' => 'text', 'required' => true]]], 'dialog');
        StaticConfigHelper::flushRuntimeCaches();
        $note = ZzGatewayNote::create(['title' => 'First', 'status' => 'open']);
        $close = fn(string $channel, array $data): mixed => $this->gateway->act('zz_note', 'close_zz_note', $this->noteContext(channel: $channel), $note->id, $data);

        expect(fn() => $close(ResourceContext::MCP, []))->toThrow(ValidationException::class)
            ->and(fn() => $close(ResourceContext::API, ['reason' => 'solved']))->toThrow(StepNotOfferedException::class);

        $close(ResourceContext::MCP, ['reason' => 'solved']);

        expect($note->refresh()->status)->toBe('done')
            ->and($note->custom_attributes)->toBe(['reason' => 'solved']);
    });
});

describe('validation', function (): void {
    it('applies the rules of the resource and names every failing field', function (): void {
        expect(fn() => $this->gateway->create('zz_note', $this->noteContext(), ['email' => 'not-an-address']))
            ->toThrow(function (ValidationException $exception): void {
                expect(array_keys($exception->errors()))->toBe(['title', 'email']);
            });
    });

    it('applies the rules of the form', function (array $change, array $refused, string $failing, array $taken): void {
        $context = $this->noteContext($this->noteForm($change));

        expect(fn() => $this->gateway->create('zz_note', $context, ['title' => 'First', ...$refused]))
            ->toThrow(function (ValidationException $exception) use ($failing): void {
                expect(array_keys($exception->errors()))->toBe([$failing]);
            })
            ->and($this->gateway->create('zz_note', $context, ['title' => 'First', ...$taken])->exists)->toBeTrue();
    })->with([
        'a minimum' => [['title' => ['min' => 3]], ['title' => 'ab'], 'title', ['title' => 'abc']],
        'the options of a select' => [['email' => ['type' => 'select', 'options' => [['value' => 'a@example.test', 'label' => 'A']]]], ['email' => 'b@example.test'], 'email', ['email' => 'a@example.test']],
        'a required field' => [['email' => ['required' => true]], [], 'email', ['email' => 'a@example.test']],
    ]);

    it('lets an update leave out a required field, never empty it', function (): void {
        $context = $this->noteContext($this->noteForm(['email' => ['required' => true]]));
        $note = ZzGatewayNote::create(['title' => 'First', 'email' => 'a@example.test']);

        expect($this->gateway->update('zz_note', $context, $note->id, ['status' => 'open'])->status)->toBe('open')
            ->and(fn() => $this->gateway->update('zz_note', $context, $note->id, ['email' => null]))->toThrow(ValidationException::class);
    });

    it('does not require a field its condition hides', function (): void {
        $context = $this->noteContext($this->noteForm(['email' => ['required' => true, 'showIf' => ['field' => 'status', 'value' => 'open']]]));

        expect($this->gateway->create('zz_note', $context, ['title' => 'Hidden', 'status' => 'done'])->exists)->toBeTrue()
            ->and(fn() => $this->gateway->create('zz_note', $context, ['title' => 'Shown', 'status' => 'open']))->toThrow(ValidationException::class);
    });

    it('keeps a stored choice outside the picklist and takes no other from outside', function (): void {
        app(PicklistRegistryService::class)->register('zzColors', fn(): array => ['red@example.test' => 'Red']);
        $context = $this->noteContext($this->noteForm(['email' => ['type' => 'select', 'options' => ['picklist' => 'zzColors']]]));
        $note = ZzGatewayNote::create(['title' => 'T', 'email' => 'old@example.test']);

        expect($this->gateway->update('zz_note', $context, $note->id, ['title' => 'U', 'email' => 'old@example.test'])->title)->toBe('U')
            ->and($this->gateway->update('zz_note', $context, $note->id, ['email' => 'red@example.test'])->email)->toBe('red@example.test')
            ->and(fn() => $this->gateway->update('zz_note', $context, $note->id, ['email' => 'old@example.test']))->toThrow(ValidationException::class)
            ->and(fn() => $this->gateway->create('zz_note', $context, ['title' => 'T', 'email' => 'old@example.test']))->toThrow(ValidationException::class);
    });

    it('accepts a reference only to a record of its type in the tenant', function (): void {
        $own = ZzGatewayNote::create(['title' => 'Own']);
        $foreign = $this->foreignNote();

        expect(fn() => $this->gateway->create('zz_note', $this->noteContext(), ['title' => 'Child', 'parent_id' => $foreign->id]))
            ->toThrow(function (ValidationException $exception): void {
                expect(array_keys($exception->errors()))->toBe(['parent_id']);
            })
            ->and($this->gateway->create('zz_note', $this->noteContext(), ['title' => 'Child', 'parent_id' => $own->id])->parent_id)->toBe($own->id);
    });
});

describe('a read-only field', function (): void {
    it('may be sent back unchanged and takes no other value', function (string $channel): void {
        $context = $this->noteContext($this->noteForm(['email' => ['readOnly' => true]]), $channel);
        $note = ZzGatewayNote::create(['title' => 'First', 'email' => 'a@example.test']);

        expect($this->gateway->update('zz_note', $context, $note->id, ['title' => 'Renamed', 'email' => 'a@example.test'])->title)->toBe('Renamed')
            ->and(fn() => $this->gateway->update('zz_note', $context, $note->id, ['email' => 'b@example.test']))
            ->toThrow(function (ValidationException $exception): void {
                expect(array_keys($exception->errors()))->toBe(['email']);
            })
            ->and(fn() => $this->gateway->create('zz_note', $context, ['title' => 'New', 'email' => 'c@example.test']))->toThrow(ValidationException::class)
            ->and($note->refresh()->email)->toBe('a@example.test');
    })->with([ResourceContext::SCREEN, ResourceContext::API]);

    it('stays protected while it is hidden', function (array $hidden, string $channel): void {
        $context = $this->noteContext($this->noteForm(['email' => ['readOnly' => true, ...$hidden]]), $channel);
        $note = ZzGatewayNote::create(['title' => 'First', 'email' => 'a@example.test']);

        expect(fn() => $this->gateway->update('zz_note', $context, $note->id, ['email' => 'b@example.test']))->toThrow(ValidationException::class)
            ->and($note->refresh()->email)->toBe('a@example.test');
    })->with([
        'show: false' => [['show' => false]],
        'an unmet showIf' => [['showIf' => 'status']],
    ])->with([ResourceContext::API, ResourceContext::MCP]);

    it('starts with the value of the resource and takes no other', function (array $form): void {
        // The hook repeats what was sent, which must not open the field.
        ZzGatewayNoteResource::$startValues = fn(array $given): array => ['status' => $given['status'] ?? 'open'];
        $create = fn(array $data): ?string => $this->gateway->create('zz_note', $this->noteContext($form), ['title' => 'New', ...$data])->status;

        expect($create([]))->toBe('open')
            ->and($create(['status' => null]))->toBe('open')
            ->and($create(['status' => 'open']))->toBe('open')
            ->and(fn() => $create(['status' => 'done']))->toThrow(ValidationException::class);
    })->with([
        'shown by the form' => [['fields' => [['field' => 'title', 'type' => 'text'], ['field' => 'status', 'type' => 'text', 'readOnly' => true]]]],
        'read by a condition alone' => [['fields' => [['field' => 'title', 'type' => 'text', 'showIfNot' => 'status']]]],
    ]);
});

describe('custom attributes', function (): void {
    it('are written by the keys the form shows, each by its rules', function (): void {
        $context = $this->noteContext($this->noteForm(further: [['field' => 'custom_attributes.shelf', 'type' => 'number', 'required' => true]]));

        expect(fn() => $this->gateway->create('zz_note', $context, ['title' => 'First', 'custom_attributes' => ['shelf' => 'top']]))->toThrow(ValidationException::class)
            ->and($this->gateway->create('zz_note', $context, ['title' => 'First', 'custom_attributes' => ['shelf' => 4]])->custom_attributes)->toBe(['shelf' => 4])
            ->and(fn() => $this->gateway->create('zz_note', $context, ['title' => 'First', 'custom_attributes' => ['shelf' => 4, 'undeclared' => 'x']]))
            ->toThrow(ValidationException::class, 'custom_attributes.undeclared');
    });

    it('are kept while only a condition reads them, even one the tenant requires', function (string $channel): void {
        app()->instance(CustomAttributeDefinitionsContract::class, new class implements CustomAttributeDefinitionsContract {
            public function fieldsFor(string $modelClass): array
            {
                return $modelClass === ZzGatewayNote::class ? [new CustomAttributeField('level', 'Level', 'text', required: true)] : [];
            }
        });
        $context = $this->noteContext(['fields' => [['field' => 'title', 'type' => 'text', 'showIfNot' => 'custom_attributes.level']]], $channel);
        $note = ZzGatewayNote::create(['title' => 'First', 'custom_attributes' => ['level' => 'low']]);

        expect(fn() => $this->gateway->update('zz_note', $context, $note->id, ['custom_attributes' => ['level' => 'high']]))->toThrow(ValidationException::class, 'cannot be changed')
            ->and($note->refresh()->custom_attributes)->toBe(['level' => 'low'])
            ->and($this->gateway->create('zz_note', $context, ['title' => 'Second'])->custom_attributes)->toBeNull();
    })->with([ResourceContext::API, ResourceContext::MCP]);
});

it('starts a new record with the defaults of the form', function (): void {
    $context = $this->noteContext($this->noteForm(['status' => ['default' => 'open']]));

    expect($this->gateway->create('zz_note', $context, ['title' => 'First'])->status)->toBe('open')
        ->and($this->gateway->create('zz_note', $context, ['title' => 'Second', 'status' => 'done'])->status)->toBe('done');
});

describe('the read shape', function (): void {
    it('holds every field, read-only ones included, under its input name', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First', 'email' => 'a@example.test', 'status' => 'open']);

        expect($this->gateway->read('zz_note', $this->noteContext(), $note->id))->toMatchArray([
            'id' => $note->id,
            'title' => 'First',
            'email' => 'a@example.test',
            'status' => 'open',
            'parent_id' => null,
            'created_at' => $note->created_at->format(DATE_ATOM),
        ]);
    });

    it('holds the field a block is shown by and a field the form does not draw', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First', 'email' => 'a@example.test', 'status' => 'open']);
        $form = ['fields' => [
            ['field' => 'email', 'type' => 'email', 'show' => false],
            ['type' => 'block', 'showIfNot' => 'status', 'fields' => [['field' => 'title', 'type' => 'text']]],
        ]];

        expect($this->gateway->read('zz_note', $this->noteContext($form), $note->id))
            ->toMatchArray(['title' => 'First', 'email' => 'a@example.test', 'status' => 'open']);
    });

    it('may be sent back as it is, a timestamp never written', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First']);
        $values = $this->gateway->read('zz_note', $this->noteContext(), $note->id);

        $this->gateway->update('zz_note', $this->noteContext(), $note->id, [...$values, 'title' => 'Second']);

        expect(fn() => $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'Third', 'created_at' => '2000-01-01T00:00:00+00:00']))
            ->toThrow(ValidationException::class, 'cannot be changed')
            ->and($note->refresh()->title)->toBe('Second')
            ->and($note->created_at->year)->not->toBe(2000);
    });
});

describe('the version of a record', function (): void {
    it('refuses an update with a stale one, while the last writer wins without', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First']);
        $version = $this->gateway->read('zz_note', $this->noteContext(), $note->id)['version'];

        $note->forceFill(['updated_at' => now()->addMinute()])->save();

        expect(fn() => $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'Mine', 'version' => $version]))
            ->toThrow(fn(ResourceRefusedException $exception) => expect($exception->isConflict())->toBeTrue())
            ->and($this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'Mine'])->title)->toBe('Mine');
    });

    it('tells two changes of the same second apart', function (): void {
        $this->freezeSecond();
        $note = ZzGatewayNote::create(['title' => 'First']);
        $version = $this->gateway->read('zz_note', $this->noteContext(), $note->id)['version'];
        $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'Theirs', 'version' => $version]);

        expect(fn() => $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'Mine', 'version' => $version]))
            ->toThrow(fn(ResourceRefusedException $exception) => expect($exception->isConflict())->toBeTrue())
            ->and($note->fresh()->title)->toBe('Theirs');
    });

    it('is after a write the one the next read answers', function (): void {
        $created = $this->gateway->create('zz_note', $this->noteContext(), ['title' => 'First']);
        $afterCreate = $this->gateway->written('zz_note', $this->noteContext(), $created)['version'];

        expect($afterCreate)->toBe($this->gateway->read('zz_note', $this->noteContext(), $created->id)['version']);

        $updated = $this->gateway->update('zz_note', $this->noteContext(), $created->id, ['title' => 'Second', 'version' => $afterCreate]);

        expect($this->gateway->written('zz_note', $this->noteContext(), $updated)['version'])
            ->toBe($this->gateway->read('zz_note', $this->noteContext(), $created->id)['version'])
            ->not->toBe($afterCreate);
    });

    it('does not change with a hidden column', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First']);
        $version = fn(): string => $this->gateway->values('zz_note', $this->noteContext(), $note->fresh()->makeHidden('email'))['version'];
        $before = $version();

        DB::table('zz_gateway_notes')->where('id', $note->id)->update(['email' => 'ada@example.com']);

        expect($version())->toBe($before);
    });

    it('is checked inside the transaction, against a change after the record was found', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First']);
        $version = $this->gateway->read('zz_note', $this->noteContext(), $note->id)['version'];
        $changedByAnother = false;

        Event::listen(TransactionBeginning::class, function () use ($note, &$changedByAnother): void {
            if (! $changedByAnother) {
                $changedByAnother = true;
                DB::table('zz_gateway_notes')->where('id', $note->id)->update(['updated_at' => now()->addMinute()]);
            }
        });

        expect(fn() => $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'Mine', 'version' => $version]))
            ->toThrow(fn(ResourceRefusedException $exception) => expect($exception->isConflict())->toBeTrue())
            ->and($changedByAnother)->toBeTrue()
            ->and(DB::table('zz_gateway_notes')->where('id', $note->id)->value('title'))->toBe('First');
    });
});

describe('a reaction', function (): void {
    it('answers the values that follow from the changed field and stores nothing', function (): void {
        expect($this->gateway->preview('zz_note', $this->noteContext(), ['title' => 'T', 'status' => 'done'], 'status'))->toBe(['email' => 'closed@example.test'])
            ->and(fn() => $this->gateway->preview('zz_note', $this->noteContext(), ['title' => 'T'], 'title'))->toThrow(InvalidArgumentException::class)
            ->and(ZzGatewayNote::query()->count())->toBe(0);
    });

    it('gets the stored record, which the person must be able to read', function (): void {
        $note = ZzGatewayNote::create(['title' => 'stored']);
        $foreign = $this->foreignNote();
        $preview = fn(?int $id): array => $this->gateway->preview('zz_note', $this->noteContext(), ['title' => 'T', 'parent_id' => 1], 'parent_id', $id);

        expect($preview(null))->toBe(['email' => 'new@example.test'])
            ->and($preview($note->id))->toBe(['email' => 'stored@example.test'])
            ->and(fn() => $preview($foreign->id))->toThrow(ModelNotFoundException::class);
    });
});

describe('the person of a call', function (): void {
    it('finds no record of another tenant', function (): void {
        $foreign = $this->foreignNote();

        expect(fn() => $this->gateway->get('zz_note', $this->noteContext(), $foreign->id))->toThrow(ModelNotFoundException::class)
            ->and(fn() => $this->gateway->update('zz_note', $this->noteContext(), $foreign->id, ['title' => 'Mine']))->toThrow(ModelNotFoundException::class)
            ->and(fn() => $this->gateway->delete('zz_note', $this->noteContext(), $foreign->id))->toThrow(ModelNotFoundException::class)
            ->and(DB::table('zz_gateway_notes')->where('id', $foreign->id)->value('title'))->toBe('Foreign');
    });

    it('writes nothing with the permission to read alone', function (): void {
        allowOnlyReading();
        $note = ZzGatewayNote::create(['title' => 'First']);

        expect($this->gateway->get('zz_note', $this->noteContext(), $note->id)->title)->toBe('First')
            ->and(fn() => $this->gateway->create('zz_note', $this->noteContext(), ['title' => 'Second']))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->update('zz_note', $this->noteContext(), $note->id, ['title' => 'Changed']))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->delete('zz_note', $this->noteContext(), $note->id))->toThrow(AuthorizationException::class)
            ->and(ZzGatewayNote::query()->pluck('title')->all())->toBe(['First']);
    });

    it('reads nothing without the permission to read and gets a record they wrote as its id alone', function (): void {
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(?NoerdUser $user, string $modelClass): bool => $modelClass !== ZzGatewayNote::class);
        $note = $this->gateway->create('zz_note', $this->noteContext(), ['title' => 'Unread']);

        expect(fn() => $this->gateway->read('zz_note', $this->noteContext(), $note->id))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->values('zz_note', $this->noteContext(), $note))->toThrow(AuthorizationException::class)
            ->and($this->gateway->written('zz_note', $this->noteContext(), $note))->toBe(['id' => $note->id]);
    });

    it('is the one the context names, never the one of the session', function (): void {
        $note = ZzGatewayNote::create(['title' => 'First']);
        $context = $this->noteContext();
        $reader = NoerdUser::factory()->create();
        NoerdTenant::query()->findOrFail($this->tenantId)->addMember($reader, Profile::User->value);
        Gate::define(AccessHelper::OBJECT_WRITE_GATE, fn(?NoerdUser $user): bool => ! $user?->is($reader));

        expect(NoerdAuth::user()->is($reader))->toBeFalse()
            ->and($this->gateway->read('zz_note', $context->as($reader), $note->id)['title'])->toBe('First')
            ->and(fn() => $this->gateway->update('zz_note', $context->as($reader), $note->id, ['title' => 'No']))->toThrow(AuthorizationException::class)
            ->and($this->gateway->update('zz_note', $context, $note->id, ['title' => 'Yes'])->title)->toBe('Yes');
    });

    it('is required and must be a member of the tenant', function (): void {
        expect(fn() => $this->gateway->list('zz_note', new ResourceContext($this->tenantId, ResourceContext::API, layout: $this->noteForm())))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->list('zz_note', $this->noteContext()->as(NoerdUser::factory()->create())))->toThrow(AuthorizationException::class);
    });
});

describe('the channels a resource opens', function (): void {
    it('refuse every operation on a channel left out, whatever other one is open', function (string $channel, string $open): void {
        $this->registerNote(['channels' => [$open]]);
        $note = ZzGatewayNote::create(['title' => 'Kept']);
        $context = $this->noteContext(channel: $channel);

        expect(fn() => $this->gateway->list('zz_note', $context))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->read('zz_note', $context, $note->id))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->create('zz_note', $context, ['title' => 'New']))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->update('zz_note', $context, $note->id, ['title' => 'Changed']))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->delete('zz_note', $context, $note->id))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->schema('zz_note', $context))->toThrow(AuthorizationException::class)
            ->and(ZzGatewayNote::query()->pluck('title')->all())->toBe(['Kept'])
            ->and($this->gateway->create('zz_note', $this->noteContext(channel: $open), ['title' => 'Open'])->exists)->toBeTrue();
    })->with([
        'the REST API' => [ResourceContext::API, ResourceContext::MCP],
        'MCP' => [ResourceContext::MCP, ResourceContext::API],
    ]);

    it('always include the screens', function (): void {
        $this->registerNote(['channels' => []]);

        expect($this->gateway->create('zz_note', $this->noteContext(channel: ResourceContext::SCREEN), ['title' => 'On screen'])->title)->toBe('On screen');
    });
});

describe('the apps and access of the screens', function (): void {
    it('refuse every channel to a person who may use none of the apps', function (string $channel): void {
        $this->writeNoteList(config: ['apps' => ['ZZ_NOT_ASSIGNED']]);
        $note = ZzGatewayNote::create(['title' => 'Kept']);
        $context = $this->noteContext(channel: $channel);

        expect(fn() => $this->gateway->list('zz_note', $context))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->read('zz_note', $context, $note->id))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->update('zz_note', $context, $note->id, ['title' => 'Changed']))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->gateway->schema('zz_note', $context))->toThrow(AuthorizationException::class)
            ->and($note->refresh()->title)->toBe('Kept');
    })->with([ResourceContext::SCREEN, ResourceContext::API, ResourceContext::MCP]);

    it('open every channel once one of the apps is usable, in any case', function (string $channel): void {
        $this->writeNoteList(config: ['apps' => ['ZZ_NOT_ASSIGNED', 'zzgate']]);

        expect($this->gateway->create('zz_note', $this->noteContext(channel: $channel), ['title' => 'Served'])->title)->toBe('Served');
    })->with([ResourceContext::SCREEN, ResourceContext::API, ResourceContext::MCP]);

    it('let in administrators alone, or every member', function (): void {
        $total = fn(): int => $this->gateway->list('zz_note', $this->noteContext(channel: ResourceContext::MCP))->total();
        $tenant = NoerdTenant::query()->findOrFail($this->tenantId);
        $this->writeNoteList(config: ['access' => 'admin']);

        expect($total)->toThrow(AuthorizationException::class);

        $tenant->setMemberProfile(NoerdAuth::user(), Profile::Admin->value);

        expect($total())->toBe(0);

        $this->writeNoteList(config: ['access' => 'members']);
        $tenant->setMemberProfile(NoerdAuth::user(), Profile::User->value);

        expect($total())->toBe(0);
    });

    it('open nothing on any channel while the YAML names neither', function (string $channel): void {
        putScreenYaml(appConfigsPath('zzgateway/lists/zz-gateway-notes-list.yml'), "title: Notes\ncolumns:\n  - field: title\n");
        StaticConfigHelper::flushRuntimeCaches();

        $this->gateway->list('zz_note', $this->noteContext(channel: $channel));
    })->with([ResourceContext::SCREEN, ResourceContext::API, ResourceContext::MCP])->throws(AuthorizationException::class);
});

it('takes the form of the owning app on every channel, whatever app is selected', function (string $channel): void {
    $this->writeNoteDetail([['field' => 'title', 'type' => 'text']]);
    $this->writeNoteDetail([['field' => 'title', 'type' => 'text'], ['field' => 'email', 'type' => 'email', 'required' => true]], 'zzgateapp');
    TenantHelper::setSelectedApp('ZZGATEAPP');

    $note = $this->gateway->create('zz_note', new ResourceContext($this->tenantId, $channel, user: NoerdAuth::user()), ['title' => 'Owner layout']);

    expect($note->title)->toBe('Owner layout');
})->with([ResourceContext::SCREEN, ResourceContext::API, ResourceContext::MCP]);
