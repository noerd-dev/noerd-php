<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Api\MembershipTokens;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\SignInBlockerRegistryService;
use Noerd\Tests\TestCase;
use Noerd\Traits\BelongsToTenant;

uses(TestCase::class, RefreshDatabase::class);

class ZzTokenNote extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_token_notes';

    protected $guarded = [];
}

class ZzTokenNoteResource extends ModelResource
{
    protected string|false|null $listYaml = 'zztoken::zz-token-notes-list';

    public static function model(): string
    {
        return ZzTokenNote::class;
    }
}

/**
 * @return list<string>
 */
function zzTokenTitles(string $token): array
{
    Auth::forgetGuards();

    return collect(test()->withToken($token)->getJson('/api/resources/zz_token_notes')->assertOk()->json('data'))
        ->pluck('title')->all();
}

beforeEach(function (): void {
    Schema::create('zz_token_notes', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->string('title');
        $table->timestamps();
    });
    $this->reopenTransaction();

    writeScreenYaml('zztoken::zz-token-notes-list', ['access' => 'admin']);
    app(ResourceRegistry::class)->register(ZzTokenNoteResource::class, 'zz_token_note', [
        'plural' => 'zz_token_notes',
        'label' => 'note',
        'channels' => ['api'],
        'fields' => ['title' => ['type' => 'string', 'required' => true]],
    ]);

    $this->first = NoerdTenant::factory()->create();
    $this->second = NoerdTenant::factory()->create();
    $this->user = NoerdUser::factory()->create();
    $this->first->addMember($this->user, 'ADMIN');
    $this->second->addMember($this->user, 'ADMIN');
    $this->user->userSetting()->updateOrCreate([], ['selected_tenant_id' => $this->second->id]);

    inTenant($this->first, fn() => ZzTokenNote::create(['title' => 'First tenant']));
    inTenant($this->second, fn() => ZzTokenNote::create(['title' => 'Second tenant']));
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zztoken'));
    app(ResourceRegistry::class)->forget('zz_token_note');
    Schema::dropIfExists('zz_token_notes');
});

it('acts as the person in the tenant of the membership, whatever tenant they selected', function (): void {
    $token = MembershipTokens::issue($this->user, $this->first->id);

    expect($token)->toStartWith('noerd_')
        ->and(zzTokenTitles($token))->toBe(['First tenant']);
});

it('stores only the hash and replaces the previous token', function (): void {
    $previous = MembershipTokens::issue($this->user, $this->first->id);
    $token = MembershipTokens::issue($this->user, $this->first->id);

    expect(DB::table('noerd_tenant_user')->where('api_token', $token)->exists())->toBeFalse()
        ->and(zzTokenTitles($token))->toBe(['First tenant']);

    Auth::forgetGuards();
    $this->withToken($previous)->getJson('/api/resources/zz_token_notes')->assertUnauthorized();
});

it('answers a refusal in JSON, also to a client that names no Accept header', function (): void {
    $this->withToken('noerd_wrong')->get('/api/resources/zz_token_notes')
        ->assertUnauthorized()
        ->assertJson(['message' => 'Unauthenticated.']);

    $token = MembershipTokens::issue($this->user, $this->first->id);
    Auth::forgetGuards();

    $this->withToken($token)->post('/api/resources/zz_token_notes', [])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/json');
});

it('gives no token without a membership, not even to a super admin', function (): void {
    expect(MembershipTokens::issue(NoerdUser::factory()->superAdmin()->create(), $this->first->id))->toBeNull();
});

it('stops working when the membership or the token ends', function (): void {
    $token = MembershipTokens::issue($this->user, $this->first->id);
    MembershipTokens::revoke($this->user, $this->first->id);

    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/resources/zz_token_notes')->assertUnauthorized();

    $token = MembershipTokens::issue($this->user, $this->first->id);
    $this->first->users()->detach($this->user->id);

    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/resources/zz_token_notes')->assertUnauthorized();
});

it('refuses what the person may no longer do in the tenant', function (): void {
    $token = MembershipTokens::issue($this->user, $this->first->id);
    $this->first->users()->updateExistingPivot($this->user->id, ['profile_key' => 'USER']);

    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/resources/zz_token_notes')->assertForbidden();
});

it('refuses the token of an account whose sign-in is blocked', function (): void {
    $token = MembershipTokens::issue($this->user, $this->first->id);
    app(SignInBlockerRegistryService::class)->register('zz.blocked', fn(NoerdUser $user): ?string => $user->is($this->user) ? 'Zz never signs in.' : null);

    $this->withToken($token)->getJson('/api/resources/zz_token_notes')->assertUnauthorized();
});

it('issues and revokes a token on the command line', function (): void {
    expect(Artisan::call('noerd:api-token', ['user' => $this->user->email, '--tenant' => (string) $this->first->id]))->toBe(0);

    $token = mb_trim(collect(explode("\n", Artisan::output()))->first(fn(string $line): bool => str_starts_with(mb_trim($line), 'noerd_')));

    expect(zzTokenTitles($token))->toBe(['First tenant']);

    $this->artisan('noerd:api-token', ['user' => (string) $this->user->id, '--tenant' => (string) $this->first->id, '--revoke' => true])->assertSuccessful();
    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/resources/zz_token_notes')->assertUnauthorized();

    $this->artisan('noerd:api-token', ['user' => $this->user->email, '--tenant' => '999999'])->assertFailed();
});

it('names the membership of a token', function (): void {
    $token = MembershipTokens::issue($this->user, $this->first->id);
    $membership = MembershipTokens::find((string) $token);

    expect($membership['user']->id)->toBe($this->user->id)
        ->and($membership['tenantId'])->toBe($this->first->id)
        ->and(MembershipTokens::find('noerd_unknown'))->toBeNull()
        ->and(MembershipTokens::find(mb_substr((string) $token, 6)))->toBeNull();
});

it('limits the calls per minute and membership', function (): void {
    config(['noerd.resources.channels.api.rate_limit' => 2]);
    $first = MembershipTokens::issue($this->user, $this->first->id);
    $second = MembershipTokens::issue($this->user, $this->second->id);

    zzTokenTitles($first);
    zzTokenTitles($first);
    Auth::forgetGuards();
    $this->withToken($first)->getJson('/api/resources/zz_token_notes')->assertTooManyRequests();

    expect(zzTokenTitles($second))->toBe(['Second tenant']);

    $this->travel(61)->seconds();
    expect(zzTokenTitles($first))->toBe(['First tenant']);
});
