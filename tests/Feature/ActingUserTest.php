<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Gate;
use Noerd\Data\ActingUser;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Middleware\ActsAsUser;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\SignInBlockerRegistryService;
use Noerd\Services\TenantContextService;
use Noerd\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

uses(TestCase::class, RefreshDatabase::class);

function zzActingMiddleware(ActingUser|Response $acting): ActsAsUser
{
    return new class ($acting) extends ActsAsUser {
        public function __construct(private readonly ActingUser|Response $acting) {}

        public static function signedIn(?NoerdUser $user): ?NoerdUser
        {
            return self::signedInUser($user);
        }

        protected function resolve(Request $request): ActingUser|Response
        {
            return $this->acting;
        }
    };
}

it('works as the person, in their tenant and language, only while the request runs', function (): void {
    $user = NoerdUser::factory()->create();
    $tenant = NoerdTenant::factory()->create();
    App::setLocale('en');

    $seen = zzActingMiddleware(new ActingUser($user, $tenant->id, 'de'))->handle(Request::create('/'), fn(): Response => new Response(implode('|', [
        NoerdAuth::user()?->id,
        TenantContextService::current(),
        App::getLocale(),
    ])));

    expect($seen->getContent())->toBe("{$user->id}|{$tenant->id}|de")
        ->and(NoerdAuth::guard()->hasUser())->toBeFalse()
        ->and(TenantContextService::current())->toBeNull()
        ->and(App::getLocale())->toBe('en');
});

it('answers a refusal without running the request', function (): void {
    $ran = false;

    $answer = zzActingMiddleware(new Response('no', 401))->handle(Request::create('/'), function () use (&$ran): Response {
        $ran = true;

        return new Response('ok');
    });

    expect($answer->getStatusCode())->toBe(401)->and($ran)->toBeFalse();
});

it('takes no account whose sign-in is blocked', function (): void {
    $user = NoerdUser::factory()->create();
    app(SignInBlockerRegistryService::class)->register('zz', fn(NoerdUser $candidate): ?string => $candidate->is($user) ? 'blocked' : null);

    expect(zzActingMiddleware(new Response())::signedIn($user))->toBeNull()
        ->and(zzActingMiddleware(new Response())::signedIn(NoerdUser::factory()->create()))->toBeInstanceOf(NoerdUser::class);
});

it('opens a tenant to its members alone, not to a super admin of the installation', function (): void {
    $member = NoerdUser::factory()->withExampleTenant()->create();
    $superAdmin = NoerdUser::factory()->superAdmin()->create();
    $tenantId = (int) $member->selected_tenant_id;

    expect(AccessHelper::canAccessTenant($tenantId, $member))->toBeTrue()
        ->and(AccessHelper::canAccessTenant(NoerdTenant::factory()->create()->id, $member))->toBeFalse()
        ->and(AccessHelper::isSuperAdmin($superAdmin))->toBeTrue()
        ->and(AccessHelper::canAccessTenant($tenantId, $superAdmin))->toBeFalse()
        ->and(AccessHelper::canAccessTenant($tenantId))->toBeFalse();

    $this->actingAs($member);

    expect(AccessHelper::canAccessTenant($tenantId))->toBeTrue();
});

it('takes an administrator for one only in the tenants they administer', function (): void {
    $foreign = NoerdTenant::factory()->create();

    expect(AccessHelper::isAdmin())->toBeFalse();

    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());

    expect(AccessHelper::isAdmin())->toBeFalse()
        ->and(AccessHelper::administersAnyTenant())->toBeFalse();

    $admin = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($admin);

    expect(AccessHelper::isAdmin(tenantId: (int) $admin->tenants()->first()->id))->toBeTrue()
        ->and(AccessHelper::isAdmin(tenantId: $foreign->id))->toBeFalse()
        ->and(AccessHelper::administersAnyTenant())->toBeTrue();
});

it('answers what a named person may do in a named tenant, through the gate of the operation', function (string $method, string $gate): void {
    $user = createNoerdUserForApp('ZZACT');
    $tenantId = (int) $user->selected_tenant_id;
    $ask = fn(int $tenant): bool => AccessHelper::{$method}($user, $tenant, 'zz-subject');

    expect($ask($tenantId))->toBeTrue()
        ->and($ask(NoerdTenant::factory()->create()->id))->toBeFalse();

    $asked = [];
    Gate::define($gate, function (NoerdUser $person, string $subject) use (&$asked): bool {
        $asked[] = [$person->id, $subject, TenantHelper::currentTenantId()];

        return false;
    });

    expect($ask($tenantId))->toBeFalse()
        ->and($asked)->toBe([[$user->id, 'zz-subject', $tenantId]]);
})->with([
    'reading' => ['canReadObjectAs', AccessHelper::OBJECT_READ_GATE],
    'writing' => ['canWriteObjectAs', AccessHelper::OBJECT_WRITE_GATE],
    'creating' => ['canCreateObjectAs', AccessHelper::OBJECT_CREATE_GATE],
    'deleting' => ['canDeleteObjectAs', AccessHelper::OBJECT_DELETE_GATE],
    'a named action' => ['canPerformActionAs', AccessHelper::ACTION_GATE],
]);
