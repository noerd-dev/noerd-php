<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Noerd\Enums\Profile;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Api\MembershipTokens;
use Noerd\Resources\ResourceContext;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNote;
use Noerd\Tests\Support\UsesGatewayNotes;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesGatewayNotes::class);

beforeEach(function (): void {
    $this->tenantId = actingAsNoerdUserForApp('ZZGATE')->selected_tenant_id;
    $this->withToken((string) MembershipTokens::issue(NoerdAuth::user(), $this->tenantId));
    $this->writeNoteDetail([
        ['field' => 'title', 'type' => 'text'],
        ['field' => 'email', 'type' => 'email'],
        ['field' => 'status', 'type' => 'text'],
    ]);

    require dirname(__DIR__, 2) . '/routes/noerd-resources-api.php';
    app('router')->getRoutes()->refreshNameLookups();
});

it('lists, creates, reads, changes and deletes the records of a resource', function (): void {
    $id = $this->postJson('/api/resources/zz_notes', ['title' => 'Via REST'])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Via REST')
        ->assertJsonMissingPath('answer')
        ->json('data.id');

    $this->getJson('/api/resources/zz_notes')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson("/api/resources/zz_notes/{$id}")->assertOk()->assertJsonPath('data.title', 'Via REST');
    $this->putJson("/api/resources/zz_notes/{$id}", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
    $this->patchJson(route('noerd.resources.update', ['zz_notes', $id]), ['status' => 'open'])->assertOk()->assertJsonPath('data.status', 'open');
    $this->deleteJson("/api/resources/zz_notes/{$id}")->assertNoContent();

    expect(ZzGatewayNote::query()->count())->toBe(0);
});

it('describes a resource, its options and what follows from a changed field', function (): void {
    $this->getJson('/api/resources/zz_notes/schema')->assertOk()->assertJsonPath('data.type', 'zz_note');
    $this->getJson('/api/resources/zz_notes/options/status')->assertOk()->assertJsonPath('data.0.value', 'open');
    $this->postJson('/api/resources/zz_notes/preview/status', ['title' => 'T', 'status' => 'done'])->assertOk()->assertExactJson(['data' => ['email' => 'closed@example.test']]);
    $this->postJson('/api/resources/zz_notes/preview/title', ['title' => 'T'])->assertNotFound();
});

it('answers what a write says once next to the record, a delete as well', function (): void {
    $id = $this->postJson('/api/resources/zz_notes', ['title' => 'Answered'])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Answered')
        ->assertJsonPath('answer.message', 'Zz noted.')
        ->assertJsonPath('answer.lines.0.value', 'zz-1')
        ->json('data.id');

    $this->deleteJson("/api/resources/zz_notes/{$id}")->assertOk()->assertExactJson(['answer' => ['message' => 'Zz gone.', 'lines' => []]]);
});

it('narrows the rows to the columns named, blanks around them ignored', function (string $columns, array $row): void {
    $note = ZzGatewayNote::create(['title' => 'Alpha', 'email' => 'alpha@example.test']);

    $this->getJson('/api/resources/zz_notes?columns=' . urlencode($columns))->assertOk()->assertJsonPath('data.0', ['id' => $note->id, ...$row]);
})->with([
    'two' => ['title, email', ['title' => 'Alpha', 'email' => 'alpha@example.test']],
    'the id every row carries' => ['id,title', ['title' => 'Alpha']],
]);

it('refuses a column no row answers and names the ones it does', function (): void {
    $this->writeNoteList(['title', 'email']);

    $this->getJson('/api/resources/zz_notes?columns=title,nowhere')
        ->assertUnprocessable()
        ->assertJsonPath('errors.columns.0', 'Unknown name: nowhere. Allowed: id, title, email.');
    $this->getJson('/api/resources/zz_notes?column=title')
        ->assertUnprocessable()
        ->assertJsonPath('errors.column.0', 'Unknown name: column. Allowed: search, view, sort, direction, page, per_page, filters, column_filters, columns.');
});

it('refuses a list where a text belongs', function (string $method, string $uri, array $body, string $name): void {
    $this->json($method, '/api/resources/zz_notes' . $uri, $body)->assertUnprocessable()->assertJsonValidationErrors($name);
})->with([
    'the columns' => ['GET', '?columns[]=title', [], 'columns'],
    'the search of the options' => ['GET', '/options/status?search[]=x', [], 'search'],
    'the record of a preview' => ['POST', '/preview/status', ['id' => [1], 'status' => 'done'], 'id'],
]);

it('refuses a preview of a field the form does not have, and takes the record as it was read', function (): void {
    $id = $this->postJson('/api/resources/zz_notes', ['title' => 'Read'])->json('data.id');
    $record = $this->getJson("/api/resources/zz_notes/{$id}")->json('data');

    $this->postJson('/api/resources/zz_notes/preview/status', [...$record, 'status' => 'done'])->assertOk()->assertJsonPath('data.email', 'closed@example.test');
    $this->postJson('/api/resources/zz_notes/preview/status', ['titel' => 'T', 'status' => 'done'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.titel.0', 'Unknown name: titel. Allowed: title, email, status.');
});

it('answers a refusal of the gateway with its HTTP status', function (): void {
    $foreign = $this->foreignNote();

    $this->postJson('/api/resources/zz_notes', ['email' => 'no-address'])->assertUnprocessable()->assertJsonValidationErrors(['title', 'email']);
    $this->getJson("/api/resources/zz_notes/{$foreign->id}")->assertNotFound();
    $this->getJson('/api/resources/nothing_here')->assertNotFound();

    Gate::define(AccessHelper::OBJECT_CREATE_GATE, fn(): bool => false);

    $this->postJson('/api/resources/zz_notes', ['title' => 'Denied'])->assertForbidden();
});

it('answers a stale version with a conflict', function (): void {
    $note = ZzGatewayNote::create(['title' => 'First']);
    $version = $this->getJson("/api/resources/zz_notes/{$note->id}")->json('data.version');
    $note->forceFill(['title' => 'Changed elsewhere', 'updated_at' => now()->addMinute()])->save();

    $this->putJson("/api/resources/zz_notes/{$note->id}", ['title' => 'Mine', 'version' => $version])->assertConflict();

    expect($note->refresh()->title)->toBe('Changed elsewhere');
});

it('does not know a resource that leaves out the REST API', function (): void {
    $this->registerNote(['channels' => [ResourceContext::MCP]]);

    $this->getJson('/api/resources/zz_notes')->assertNotFound();
    $this->postJson('/api/resources/zz_notes', ['title' => 'Closed'])->assertNotFound();

    expect(ZzGatewayNote::query()->count())->toBe(0);
});

describe('the token', function (): void {
    it('is required, even in a signed-in session', function (): void {
        $this->withoutToken()->getJson('/api/resources/zz_notes')->assertUnauthorized();
    });

    it('lets in any member of the tenant, with their own permissions', function (): void {
        $member = NoerdUser::factory()->create();
        NoerdTenant::query()->findOrFail($this->tenantId)->addMember($member, Profile::User->value);
        Gate::define(AccessHelper::OBJECT_CREATE_GATE, fn(?NoerdUser $user): bool => ! $user?->is($member));
        $this->withToken((string) MembershipTokens::issue($member, $this->tenantId));

        $this->getJson('/api/resources/zz_notes')->assertOk();
        $this->postJson('/api/resources/zz_notes', ['title' => 'Denied'])->assertForbidden();
    });

    it('is not even looked at past the limit of an address', function (): void {
        config(['noerd.resources.channels.api.rate_limit_per_ip' => 2]);
        $this->withoutToken();

        $this->getJson('/api/resources/zz_notes')->assertUnauthorized();
        $this->getJson('/api/resources/zz_notes')->assertUnauthorized();
        $this->getJson('/api/resources/zz_notes')->assertTooManyRequests();
    });
});
