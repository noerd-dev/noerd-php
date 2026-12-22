<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Api\MembershipTokens;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->tenant, $this->otherTenant] = NoerdTenant::factory()->count(2)->create()->all();
    $this->user = NoerdUser::factory()->create();
    $this->tenant->addMember($this->user, 'USER');
});

it('refuses a person it does not find', function (): void {
    $this->artisan('noerd:api-token', ['user' => 'zz-nobody@example.com', '--tenant' => (string) $this->tenant->id])
        ->expectsOutputToContain('No user [zz-nobody@example.com].')
        ->assertFailed();
});

it('refuses a tenant the person is no member of', function (array $options): void {
    $this->artisan('noerd:api-token', ['user' => $this->user->email, '--tenant' => (string) $this->otherTenant->id, ...$options])
        ->expectsOutputToContain("The user is no member of the tenant {$this->otherTenant->name} [{$this->otherTenant->id}].")
        ->assertFailed();

    expect(DB::table('noerd_tenant_user')->whereNotNull('api_token')->exists())->toBeFalse();
})->with([
    'issuing a token' => [[]],
    'revoking one' => [['--revoke' => true]],
]);

it('revokes the token of the named tenant only', function (): void {
    $this->otherTenant->addMember($this->user, 'USER');
    $revoked = MembershipTokens::issue($this->user, $this->tenant->id);
    $kept = MembershipTokens::issue($this->user, $this->otherTenant->id);

    $this->artisan('noerd:api-token', ['user' => $this->user->email, '--tenant' => (string) $this->tenant->id, '--revoke' => true])
        ->expectsOutputToContain('The token was revoked.')
        ->assertSuccessful();

    expect(MembershipTokens::find($revoked))->toBeNull()
        ->and(MembershipTokens::find($kept)['tenantId'])->toBe($this->otherTenant->id);
});

it('takes the tenant by its name, the only one without asking, and asks among several', function (): void {
    $issues = fn(array $options) => $this->artisan('noerd:api-token', ['user' => $this->user->email, ...$options]);
    $this->tenant->update(['name' => 'Zz Acme']);

    $issues(['--tenant' => 'Zz Acme'])->expectsOutputToContain('The token of the membership')->assertSuccessful()->run();
    $issues([])->expectsQuestion('Which tenant does the token act in?', $this->tenant->id)->assertSuccessful()->run();
    $issues(['--no-interaction' => true])->expectsOutputToContain('pass --tenant')->assertFailed()->run();

    $this->otherTenant->delete();
    $issues(['--no-interaction' => true])->assertSuccessful()->run();
});
