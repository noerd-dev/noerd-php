<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdUser;
use Noerd\Notifications\NoerdResetPassword;
use Noerd\Presenters\ShellPresenter;
use Noerd\Shell\ShellRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('the login page', function (): void {
    it('shows a guest the way to sign in', function (): void {
        $this->get(route('noerd.login'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/auth/Login')
                ->where('passwordLogin', true)
                ->where('auth.user', null)
                ->where('shell', null)
                ->has('translations'));
    });

    it('shows the entries modules put on the login page, in their order', function (): void {
        $shellRegistry = app(ShellRegistry::class);
        $shellRegistry->login('zz.second', fn(): array => ['n' => 2], sort: 200);
        $shellRegistry->login('zz.first', fn(): array => ['n' => 1], sort: 10);
        $shellRegistry->login('zz.nothing', fn(): ?array => null);
        $shellRegistry->login('zz.broken', fn(): array => throw new RuntimeException('zz entry failed'));

        $this->get(route('noerd.login'))
            ->assertInertia(fn(AssertableInertia $page) => $page->where('entries', [
                ['key' => 'zz.first', 'props' => ['n' => 1]],
                ['key' => 'zz.second', 'props' => ['n' => 2]],
            ]));
    });

    it('is where a guest who asks for a page ends up', function (): void {
        $this->get(route('noerd.apps'))->assertRedirect(route('noerd.login'));
    });

    it('leads a signed-in person to the apps, as every page for guests does', function (string $route, array $parameters): void {
        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create(), NoerdAuth::GUARD);

        $this->get(route($route, $parameters))->assertRedirect(route('noerd.apps', absolute: false));
    })->with([
        'login' => ['noerd.login', []],
        'forgotten password' => ['noerd.password.request', []],
        'new password' => ['noerd.password.reset', ['token' => 'zz']],
    ]);

    it('takes no other sign-in while a person is signed in', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();
        $other = NoerdUser::factory()->withExampleTenant()->create();
        $this->actingAs($user, NoerdAuth::GUARD);

        $this->post(route('noerd.login.store'), ['login' => $other->email, 'password' => 'password'])->assertRedirect(route('noerd.apps', absolute: false));

        expect(NoerdAuth::id())->toBe($user->id);
    });
});

describe('signing in', function (): void {
    it('leads a person to the apps', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();

        $this->post(route('noerd.login.store'), ['login' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('noerd.apps', absolute: false));

        expect(NoerdAuth::id())->toBe($user->id);
    });

    it('leads a person back to the page they asked for', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();
        $this->get(route('noerd.profile'))->assertRedirect(route('noerd.login'));

        $this->post(route('noerd.login.store'), ['login' => $user->email, 'password' => 'password'])->assertRedirect(route('noerd.profile'));
    });

    it('refuses a sign-in name without an @ while it is the e-mail address', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create(['email' => 'jane@example.com']);

        $this->from(route('noerd.login'))
            ->post(route('noerd.login.store'), ['login' => 'jane', 'password' => 'password'])
            ->assertSessionHasErrors('login');

        expect(NoerdAuth::check())->toBeFalse();
    });

    it('answers a wrong password at the login field and locks out after five attempts', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();

        foreach (range(1, 5) as $_) {
            $this->from(route('noerd.login'))
                ->post(route('noerd.login.store'), ['login' => $user->email, 'password' => 'wrong'])
                ->assertSessionHasErrors('login');
        }

        $this->post(route('noerd.login.store'), ['login' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('login');

        expect(NoerdAuth::check())->toBeFalse();
    });

    it('stops trying many accounts from one address after twenty failures', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();

        foreach (range(1, 20) as $attempt) {
            $this->post(route('noerd.login.store'), ['login' => "nobody{$attempt}@example.com", 'password' => 'wrong']);
        }

        $this->post(route('noerd.login.store'), ['login' => $user->email, 'password' => 'password'])->assertSessionHasErrors('login');

        expect(NoerdAuth::check())->toBeFalse();
    });

    describe('by username', function (): void {
        beforeEach(fn() => config(['noerd.features.username_login' => true]));

        it('asks for the username on the login page', function (): void {
            $this->get(route('noerd.login'))
                ->assertInertia(fn(AssertableInertia $page) => $page
                    ->where('usernameLogin', true)
                    ->where('loginLabel', 'Username'));
        });

        it('signs a person in by their username', function (string $username): void {
            $user = NoerdUser::factory()->withExampleTenant()->create(['username' => $username]);

            $this->post(route('noerd.login.store'), ['login' => mb_strtoupper($username), 'password' => 'password'])
                ->assertRedirect();

            expect(NoerdAuth::id())->toBe($user->id);
        })->with(['a plain name' => 'm.muster', 'in the form of an address' => 'm.muster@example.com']);

        it('does not sign a person in by their e-mail address', function (): void {
            $user = NoerdUser::factory()->withExampleTenant()->create(['email' => 'jane@example.com', 'username' => 'jane']);

            $this->from(route('noerd.login'))
                ->post(route('noerd.login.store'), ['login' => 'jane@example.com', 'password' => 'password'])
                ->assertSessionHasErrors('login');

            expect(NoerdAuth::check())->toBeFalse();
        });
    });
});

describe('signing out', function (): void {
    it('ends the old session, so a copied cookie signs nobody in', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();
        $this->actingAs($user);

        $session = app('session')->driver();
        $session->put('copied', true);
        $session->save();
        $oldId = $session->getId();

        $this->withCookie(config('session.cookie'), $oldId)
            ->post(route('noerd.logout'))->assertRedirect(route('noerd.login'));

        expect($session->getHandler()->read($oldId))->toBe('')
            ->and(NoerdAuth::check())->toBeFalse();
    });

    it('forgets where the person wanted to go and their choices, never the session of the host', function (): void {
        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create(), NoerdAuth::guardName())
            ->withSession(['noerd' => ['zz' => 'choice'], 'url.intended' => '/zz-secret', 'zz_host' => 'kept'])
            ->post(route('noerd.logout'))
            ->assertSessionMissing('noerd.zz')
            ->assertSessionMissing('url.intended')
            ->assertSessionHas('zz_host', 'kept');
    });

    it('answers a visit after the session ended with 401, so nothing entered is lost', function (): void {
        $this->post(route('noerd.shell.state'), [], ['X-Inertia' => 'true'])->assertUnauthorized();
        $this->get(route('noerd.apps'), ['X-Inertia' => 'true'])->assertUnauthorized();
    });
});

describe('a forgotten password', function (): void {
    it('starts with a form that leads back to the login', function (): void {
        $this->get(route('noerd.password.request'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
            ->component('noerd/auth/ForgotPassword')
            ->where('loginUrl', route('noerd.login', absolute: false)));
    });

    it('mails the link whatever the spelling of the address, and answers an unknown one alike', function (): void {
        Notification::fake();
        $user = NoerdUser::factory()->withExampleTenant()->create(['email' => 'Ada@Example.com']);
        $status = fn(string $email): ?string => $this->post(route('noerd.password.email'), ['email' => $email])->assertSessionHasNoErrors()->baseResponse->getSession()->get('status');

        expect($status('ada@example.com'))->not->toBeNull()->toBe($status('nobody@example.com'));
        Notification::assertSentToTimes($user, NoerdResetPassword::class, 1);
    });

    it('sends from one address five links only, whatever the accounts', function (): void {
        Notification::fake();

        foreach (range(1, 5) as $attempt) {
            $this->post(route('noerd.password.email'), ['email' => "nobody{$attempt}@example.com"])->assertSessionHasNoErrors();
        }

        $user = NoerdUser::factory()->withExampleTenant()->create();
        $this->post(route('noerd.password.email'), ['email' => $user->email])->assertSessionHasErrors('email');
        Notification::assertNothingSent();
    });

    it('sets the new password with the link once', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create(['remember_token' => 'old-token']);
        $token = NoerdAuth::broker()->createToken($user);
        $reset = fn(string $password, ?string $repeated = null) => $this->post(route('noerd.password.update'), [
            'token' => $token, 'email' => $user->email, 'password' => $password, 'password_confirmation' => $repeated ?? $password,
        ]);

        $this->get(route('noerd.password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page->component('noerd/auth/ResetPassword')->where('token', $token)->where('email', $user->email));

        $reset('A-long-password-1', 'Another-password-1')->assertSessionHasErrors('password');
        $reset('A-long-password-1')->assertRedirect(route('noerd.login'))->assertSessionHasNoErrors();

        expect(Hash::check('A-long-password-1', $user->refresh()->password))->toBeTrue()
            ->and($user->remember_token)->not->toBe('old-token');

        $reset('A-long-password-2')->assertSessionHasErrors('email');
        expect(Hash::check('A-long-password-1', $user->refresh()->password))->toBeTrue();
    });

    it('does not tell from a reset whether an account exists, and limits the tries', function (): void {
        NoerdUser::factory()->withExampleTenant()->create(['email' => 'ada@example.com']);
        $reset = fn(string $email) => $this->from('/')->post(route('noerd.password.update'), [
            'token' => 'zz-invalid',
            'email' => $email,
            'password' => 'A-long-password-1',
            'password_confirmation' => 'A-long-password-1',
        ]);
        $message = fn($response): string => $response->baseResponse->getSession()->get('errors')->first('email');

        expect($message($reset('ada@example.com')))->toBe($message($reset('nobody@example.com')));

        foreach (range(1, 4) as $_) {
            $reset('ada@example.com');
        }

        $reset('ada@example.com')->assertTooManyRequests();
    });
});

describe('the shell', function (): void {
    it('shows the apps of the tenant', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();

        $this->actingAs($user)
            ->get(route('noerd.apps'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/Apps')
                ->has('apps')
                ->where('auth.user.id', $user->id)
                ->has('tenant.id')
                ->has('shell.urls.logout')
                ->has('shell.apps'));
    });

    it('names the apps in the language of the person', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();
        $app = NoerdApp::factory()->create(['name' => 'ZZSHELL', 'title' => 'Zz Shell App', 'route' => 'zzshell']);
        Route::get('zz-shell', fn() => 'ok')->name('zzshell');
        Route::getRoutes()->refreshNameLookups();
        $this->actingAs($user);
        TenantHelper::getSelectedTenant()->tenantApps()->attach($app->id);
        TenantHelper::clearCache();
        Lang::addLines(['*.Zz Shell App' => 'Zz Schale'], 'de');
        app()->setLocale('de');

        expect(collect(ShellPresenter::apps())->firstWhere('name', 'ZZSHELL')['title'] ?? null)->toBe('Zz Schale');
    });
});
