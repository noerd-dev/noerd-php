<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Enums\Profile;
use Noerd\Events\TenantMemberRemoved;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Middleware\NoerdAuthenticateSession;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Notifications\ConfirmEmailAddressNotification;
use Noerd\Notifications\EmailAddressChangedNotification;
use Noerd\Services\ImpersonationService;
use Noerd\Services\NoerdUserAccountService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = NoerdUser::factory()->withExampleTenant()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $this->actingAs($this->user);
});

describe('the pages', function (): void {
    it('shows the account with its forms and the profile navigation', function (): void {
        $this->get(route('noerd.profile'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/profile/Account')
                ->where('profile.name', 'Ada Lovelace')
                ->where('profile.email', 'ada@example.com')
                ->where('profile.emailRequired', true)
                ->where('passwordLogin', true)
                ->where('urls.update', route('noerd.profile.update', absolute: false))
                ->where('shell.selectedApp', TenantHelper::PROFILE_APP)
                ->where('shell.navigation.blocks', fn($blocks): bool => collect($blocks)->flatMap(fn(array $block): array => $block['entries'])
                    ->where('isActive', true)->pluck('link.url')->all() === [route('noerd.profile', absolute: false)])
                ->where('shell.user.profileUrl', route('noerd.profile', absolute: false)));
    });

    it('shows the language and the number format with what to choose from', function (): void {
        $this->get(route('noerd.profile.language'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/profile/Language')
                ->has('language.options')
                ->has('locale.options.0.value')
                ->where('locale.value', fn(string $value): bool => $value !== ''));
    });

    it('shows the tenants of the person with the profile held in each', function (): void {
        NoerdTenant::factory()->create(['name' => 'Foreign Inc.']);

        $this->get(route('noerd.profile.tenants'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/profile/Tenants')
                ->has('tenants', 1)
                ->where('tenants.0.id', $this->user->selected_tenant_id)
                ->where('tenants.0.profile', __('No profile')));

        $this->user->tenants()->updateExistingPivot($this->user->selected_tenant_id, ['profile_key' => Profile::Admin->value]);
        $this->actingAs($this->user->fresh())->get(route('noerd.profile.tenants'))
            ->assertInertia(fn(AssertableInertia $page) => $page->where('tenants.0.profile', Profile::Admin->label()));
    });

    it('shows the page that deletes the account', function (): void {
        $this->get(route('noerd.profile.account.delete'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/profile/Delete')
                ->where('urls.destroy', route('noerd.profile.account.destroy', absolute: false)));
    });
});

describe('the account', function (): void {
    it('stores the name and mails a link to a new address, which counts only once the link is opened', function (): void {
        Notification::fake();
        $this->user->forceFill(['email_verified_at' => null])->save();

        $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.update'), ['name' => 'Ada King', 'email' => 'ada.king@example.com', 'current_password' => 'password'])
            ->assertRedirect(route('noerd.profile'))
            ->assertSessionHasNoErrors();

        expect($this->user->fresh()->only('name', 'email'))->toBe(['name' => 'Ada King', 'email' => 'ada@example.com']);
        $this->get(route('noerd.profile'))->assertInertia(fn(AssertableInertia $page) => $page
            ->where('pendingAddress', 'ada.king@example.com')
            ->where('profile.email', 'ada@example.com'));

        $url = null;
        Notification::assertSentOnDemand(ConfirmEmailAddressNotification::class, function (ConfirmEmailAddressNotification $notification, array $channels, object $notifiable) use (&$url): bool {
            $url = $notification->toMail($notifiable)->actionUrl;

            return $notifiable->routes['mail'] === 'ada.king@example.com';
        });

        $this->get($url)->assertRedirect(route('noerd.profile'));

        expect($this->user->fresh()->email)->toBe('ada.king@example.com')
            ->and($this->user->fresh()->email_verified_at)->not->toBeNull();
    });

    it('refuses a new address without the current password', function (): void {
        $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'mallory@example.com'])
            ->assertSessionHasErrors('current_password');

        $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'mallory@example.com', 'current_password' => 'not-the-password'])
            ->assertSessionHasErrors('current_password');

        expect($this->user->fresh()->email)->toBe('ada@example.com');
    });

    it('refuses every password after five wrong ones for a new address, and stores the name without one', function (): void {
        $guess = fn(string $password) => $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'mallory@example.com', 'current_password' => $password]);

        foreach (range(1, 5) as $_) {
            $guess('not-the-password')->assertSessionHasErrors(['current_password' => __('validation.current_password')]);
        }

        $guess('password')->assertSessionHasErrors('current_password');
        expect($this->user->fresh()->email)->toBe('ada@example.com');

        $this->put(route('noerd.profile.update'), ['name' => 'Ada King', 'email' => 'ada@example.com'])->assertSessionHasNoErrors();
        expect($this->user->fresh()->name)->toBe('Ada King');
    });

    it('tells the previous address of a new one', function (): void {
        Notification::fake();

        $this->get((new ConfirmEmailAddressNotification($this->user, 'ada.king@example.com'))->url())->assertRedirect(route('noerd.profile'));

        Notification::assertSentOnDemand(
            EmailAddressChangedNotification::class,
            fn(EmailAddressChangedNotification $notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'ada@example.com'
                && $notification->newAddress === 'ada.king@example.com',
        );
    });

    it('locks the address while password logins are switched off, the name stays open', function (string $address): void {
        Notification::fake();
        config(['noerd.features.password_login' => false, 'noerd.features.username_login' => true]);

        $this->get(route('noerd.profile'))->assertInertia(fn(AssertableInertia $page) => $page->where('emailLocked', fn(?string $reason): bool => filled($reason)));
        $this->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => $address])->assertSessionHasErrors('email');
        expect($this->user->fresh()->email)->toBe('ada@example.com');

        $this->put(route('noerd.profile.update'), ['name' => 'Ada King', 'email' => 'ada@example.com'])->assertSessionHasNoErrors();
        expect($this->user->fresh()->name)->toBe('Ada King');
        Notification::assertNothingSent();
    })->with(['a new one' => 'ada.king@example.com', 'none' => '']);

    it('mails at most five links an hour', function (): void {
        Notification::fake();
        $ask = fn(int $number) => $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => "ada{$number}@example.com", 'current_password' => 'password']);

        foreach (range(1, 5) as $number) {
            $ask($number)->assertSessionHasNoErrors();
        }

        $ask(6)->assertSessionHasErrors('email');
        Notification::assertSentOnDemandTimes(ConfirmEmailAddressNotification::class, 5);
    });

    it('never gives the membership of a person to an account that only claimed their address', function (): void {
        Notification::fake();
        $admin = NoerdUser::factory()->adminUser()->create();
        $this->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'grace@example.com', 'current_password' => 'password'])->assertSessionHasNoErrors();

        $this->actingAs($admin);
        $created = app(NoerdUserAccountService::class)->create($admin, (int) $admin->selected_tenant_id, [
            'name' => 'Grace Hopper',
            'email' => 'grace@example.com',
            'locale' => 'en',
            'format_locale' => 'en-US',
            'memberships' => [$admin->selected_tenant_id => ['has_access' => true, 'profile' => Profile::Admin->value]],
        ]);

        expect($created->is($this->user))->toBeFalse()
            ->and($this->user->tenants()->whereKey($admin->selected_tenant_id)->exists())->toBeFalse();
    });

    it('answers a taken address at the field', function (): void {
        NoerdUser::factory()->create(['email' => 'taken@example.com']);

        $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'taken@example.com'])
            ->assertSessionHasErrors('email');

        expect($this->user->fresh()->email)->toBe('ada@example.com');
    });

    it('lets an account go without an address while usernames are on', function (): void {
        config(['noerd.features.username_login' => true]);
        $this->user->forceFill(['username' => 'ada'])->save();

        $this->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => '', 'current_password' => 'password'])->assertSessionHasNoErrors();

        expect($this->user->fresh()->email)->toBeNull();
    });

    it('refuses an address that is the username of another account', function (): void {
        config(['noerd.features.username_login' => true]);
        NoerdUser::factory()->create(['email' => 'other@example.com', 'username' => 'ada.new@example.com']);
        config(['noerd.features.username_login' => false]);

        $this->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'ada.new@example.com', 'current_password' => 'password'])
            ->assertSessionHasErrors('email');
    });
});

describe('the link of a new address', function (): void {
    beforeEach(function (): void {
        Notification::fake();
        $this->link = (new ConfirmEmailAddressNotification($this->user, 'ada.king@example.com'))->url();
    });

    it('is refused for another account, changed or expired', function (Closure $open): void {
        $open->call($this)->assertForbidden();

        expect(NoerdUser::query()->where('email', 'ada.king@example.com')->exists())->toBeFalse();
    })->with([
        'another account' => [fn() => $this->actingAs(NoerdUser::factory()->withExampleTenant()->create())->get($this->link)],
        'another address' => [fn() => $this->get(str_replace('ada.king', 'grace', $this->link))],
        'expired' => [function () {
            $this->travel(ConfirmEmailAddressNotification::EXPIRES_IN_MINUTES + 1)->minutes();

            return $this->get($this->link);
        }],
    ]);

    it('asks a guest to sign in first', function (): void {
        NoerdAuth::guard()->logout();

        $this->get($this->link)->assertRedirect(route('noerd.login'));
    });

    it('changes nothing once it is out of date', function (Closure $meanwhile): void {
        $meanwhile->call($this);
        $address = $this->user->fresh()->email;

        $this->actingAs($this->user->fresh())->get($this->link)
            ->assertRedirect(route('noerd.profile'))
            ->assertInertiaFlash('error', __('This link is no longer valid.'));

        expect($this->user->fresh()->email)->toBe($address);
    })->with([
        'the address was taken' => [fn() => NoerdUser::factory()->create(['email' => 'ada.king@example.com'])],
        'the account has another address' => [fn() => $this->user->update(['email' => 'ada.new@example.com'])],
        'password logins were switched off' => [fn() => config(['noerd.features.password_login' => false])],
    ]);

    it('is closed while an administrator is signed in as the person', function (): void {
        $admin = NoerdUser::factory()->adminUser()->create();
        NoerdTenant::query()->findOrFail($admin->selected_tenant_id)->addMember($this->user, Profile::User->value);
        $this->actingAs($admin);
        ImpersonationService::start($this->user);

        $this->get($this->link)->assertForbidden();
    });
});

describe('the limits', function (): void {
    it('counts the uploads of a form apart from the password', function (): void {
        foreach (range(1, 6) as $ignored) {
            $this->deleteJson(route('noerd.uploads.destroy', ['upload' => 'zz-upload']));
        }

        $this->put(route('noerd.profile.password.update'), ['current_password' => 'password', 'password' => 'a-New-pass-phrase-42', 'password_confirmation' => 'a-New-pass-phrase-42'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    });

    it('gives every purpose a counter of its own', function (): void {
        $counters = collect(Route::getRoutes()->getRoutesByName())
            ->filter(fn(RoutingRoute $route, string $name): bool => str_starts_with($name, 'noerd.') && ! str_starts_with($name, 'noerd.resources.'))
            ->flatMap(fn(RoutingRoute $route): array => array_filter($route->gatherMiddleware(), fn(mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle:')))
            ->map(fn(string $throttle): ?string => explode(',', $throttle)[2] ?? null);

        expect($counters)->not->toBeEmpty()
            ->and($counters->all())->not->toContain(null)
            ->and($counters->duplicates())->toBeEmpty();
    });
});

describe('the password', function (): void {
    beforeEach(function (): void {
        $this->newPassword = ['current_password' => 'password', 'password' => 'a-New-pass-phrase-42', 'password_confirmation' => 'a-New-pass-phrase-42'];
    });

    it('is changed with the current one', function (): void {
        $this->put(route('noerd.profile.password.update'), $this->newPassword)->assertSessionHasNoErrors();

        expect(Hash::check('a-New-pass-phrase-42', (string) $this->user->fresh()->password))->toBeTrue();
    });

    it('signs every other session of the account out, the own one stays', function (): void {
        $otherSession = [
            'password_hash_' . NoerdAuth::guardName() => NoerdAuth::guard()->hashPasswordForCookie((string) $this->user->password),
            NoerdAuthenticateSession::ACCOUNT_KEY => $this->user->id,
        ];

        $this->put(route('noerd.profile.password.update'), $this->newPassword)->assertSessionHasNoErrors();

        $this->get(route('noerd.profile'))->assertOk();

        $this->withSession($otherSession)->get(route('noerd.profile'))->assertRedirect(route('noerd.login'));
    });

    it('keeps a session that goes on as another account', function (): void {
        $this->get(route('noerd.profile'))->assertOk();

        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());

        $this->get(route('noerd.profile'))->assertOk();
    });

    it('stays with a wrong current one', function (): void {
        $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.password.update'), [...$this->newPassword, 'current_password' => 'not-the-password'])
            ->assertSessionHasErrors('current_password');

        expect(Hash::check('password', (string) $this->user->fresh()->password))->toBeTrue();
    });

    it('names the fields by their labels in its messages', function (): void {
        $this->from(route('noerd.profile'))
            ->put(route('noerd.profile.password.update'), ['current_password' => '', 'password' => ''])
            ->assertSessionHasErrors([
                'current_password' => __('validation.required', ['attribute' => __('Current Password')]),
                'password' => __('validation.required', ['attribute' => __('New Password')]),
            ]);
    });

    it('does not exist while password logins are switched off', function (): void {
        config(['noerd.features.password_login' => false]);

        $this->put(route('noerd.profile.password.update'), $this->newPassword)->assertNotFound();
    });
});

describe('the language and the number format', function (): void {
    it('stores a language the tenant has switched on', function (): void {
        addTenantLanguage((int) $this->user->selected_tenant_id);
        expect($this->user->locale)->toBe('en');

        $this->put(route('noerd.profile.language.update'), ['locale' => 'de'], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJsonPath('flash.message', __('Saved', locale: 'de'));

        expect($this->user->fresh()->locale)->toBe('de');
    });

    it('refuses a language the tenant has not switched on', function (): void {
        $this->from(route('noerd.profile.language'))
            ->put(route('noerd.profile.language.update'), ['locale' => 'xx'])
            ->assertSessionHasErrors('locale');
    });

    it('stores a supported number format and refuses any other', function (): void {
        $this->put(route('noerd.profile.locale.update'), ['format_locale' => 'en-GB'])->assertSessionHasNoErrors();

        expect($this->user->fresh()->format_locale)->toBe('en-GB');

        $this->from(route('noerd.profile.language'))
            ->put(route('noerd.profile.locale.update'), ['format_locale' => 'zz-ZZ'])
            ->assertSessionHasErrors('format_locale');
    });
});

describe('deleting the account', function (): void {
    it('needs the password', function (): void {
        $this->from(route('noerd.profile.account.delete'))
            ->delete(route('noerd.profile.account.destroy'), ['password' => 'not-the-password'])
            ->assertSessionHasErrors('password');

        expect($this->user->fresh())->not->toBeNull();
    });

    it('asks for the sign-in name where there is no password to ask for', function (bool $passwordLogin): void {
        config(['noerd.features.password_login' => $passwordLogin]);

        if ($passwordLogin) {
            // Past the hashed cast, as an import leaves it.
            NoerdUser::query()->whereKey($this->user->id)->toBase()->update(['password' => '']);
            $this->actingAs($this->user->fresh());
        }

        $this->get(route('noerd.profile.account.delete'))
            ->assertInertia(fn(AssertableInertia $page) => $page->where('loginName', $this->user->loginName()));

        foreach ([[], ['login_name' => 'somebody@example.com'], ['password' => 'password']] as $input) {
            $this->delete(route('noerd.profile.account.destroy'), $input)->assertSessionHasErrors('login_name');
        }

        expect($this->user->fresh())->not->toBeNull();

        $this->delete(route('noerd.profile.account.destroy'), ['login_name' => ' ' . mb_strtoupper($this->user->loginName()) . ' '])->assertSessionHasNoErrors();

        expect($this->user->fresh())->toBeNull();
    })->with(['password login off' => false, 'an account without a password' => true]);

    it('never takes the sign-in name in place of a password', function (): void {
        $this->get(route('noerd.profile.account.delete'))->assertInertia(fn(AssertableInertia $page) => $page->where('loginName', null));
        $this->delete(route('noerd.profile.account.destroy'), ['login_name' => $this->user->loginName()])->assertSessionHasErrors('password');

        expect($this->user->fresh())->not->toBeNull();
    });

    it('keeps the last administrator of a tenant and says so at the field that is shown', function (bool $passwordLogin, string $field): void {
        config(['noerd.features.password_login' => $passwordLogin]);
        $admin = NoerdUser::factory()->adminUser()->create();

        $this->actingAs($admin)
            ->delete(route('noerd.profile.account.destroy'), ['password' => 'password', 'login_name' => $admin->loginName()])
            ->assertSessionHasErrors([$field => "You are the only administrator of {$admin->tenants()->first()->name}. Assign another administrator first."]);

        expect($admin->fresh())->not->toBeNull();
    })->with(['password' => [true, 'password'], 'sign-in name' => [false, 'login_name']]);

    it('does not exist while the installation switched it off', function (): void {
        $this->get(route('noerd.profile'))->assertInertia(fn(AssertableInertia $page) => $page->where('shell', fn($shell) => str_contains(json_encode($shell), json_encode(route('noerd.profile.account.delete', absolute: false)))));

        config(['noerd.features.account_deletion' => false]);
        app()->forgetScopedInstances();

        $this->get(route('noerd.profile.account.delete'))->assertNotFound();
        $this->delete(route('noerd.profile.account.destroy'), ['password' => 'password'])->assertNotFound();
        $this->get(route('noerd.profile'))->assertInertia(fn(AssertableInertia $page) => $page->where('shell', fn($shell) => ! str_contains(json_encode($shell), json_encode(route('noerd.profile.account.delete', absolute: false)))));

        expect($this->user->fresh())->not->toBeNull();
    });

    it('removes the account, ends its memberships and signs the person out', function (): void {
        $tenantId = $this->user->selected_tenant_id;
        expect($this->user->userSetting()->exists())->toBeTrue();

        $this->delete(route('noerd.profile.account.destroy'), ['password' => 'password'], ['X-Inertia' => 'true'])
            ->assertConflict()
            ->assertHeader('X-Inertia-Location', '/');

        expect(NoerdUser::find($this->user->id))->toBeNull()
            ->and($this->user->userSetting()->exists())->toBeFalse()
            ->and(NoerdTenant::find($tenantId)->users()->whereKey($this->user->id)->exists())->toBeFalse()
            ->and(NoerdAuth::check())->toBeFalse();
    });

    it('tells the modules of every membership that ends', function (): void {
        Event::fake([TenantMemberRemoved::class]);
        NoerdTenant::factory()->create()->addMember($this->user, Profile::User->value);
        $tenantIds = $this->user->tenants()->pluck('noerd_tenants.id')->all();

        $this->delete(route('noerd.profile.account.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();

        expect($tenantIds)->toHaveCount(2)
            ->and(Event::dispatched(TenantMemberRemoved::class)->map(fn(array $event): int => $event[0]->tenantId)->all())->toEqualCanonicalizing($tenantIds);
    });
});

describe('while an administrator is signed in as the person', function (): void {
    beforeEach(function (): void {
        $this->withSession(['impersonating_from' => 999]);
    });

    it('opens the profile and saves what needs no password', function (): void {
        expect(ImpersonationService::active())->toBeTrue();

        $this->get(route('noerd.profile'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page->where('shell.user.profileUrl', route('noerd.profile', absolute: false)));
        $this->put(route('noerd.profile.update'), ['name' => 'Ada King', 'email' => 'ada@example.com'])->assertSessionHasNoErrors();

        expect($this->user->fresh()->name)->toBe('Ada King');
    });

    it('changes neither address nor password without the current password', function (): void {
        $password = $this->user->password;

        $this->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'mallory@example.com'])->assertSessionHasErrors('current_password');
        $this->put(route('noerd.profile.password.update'), ['current_password' => 'not-the-password', 'password' => 'New-secret-123', 'password_confirmation' => 'New-secret-123'])
            ->assertSessionHasErrors('current_password');

        expect($this->user->fresh())->email->toBe('ada@example.com')->password->toBe($password);
    });

    it('keeps the address of an account without a password', function (): void {
        config(['noerd.features.password_login' => false]);

        $this->put(route('noerd.profile.update'), ['name' => 'Ada', 'email' => 'mallory@example.com'])->assertSessionHasErrors('email');

        expect($this->user->fresh()->email)->toBe('ada@example.com');
    });

    it('never deletes the account', function (bool $passwordLogin): void {
        config(['noerd.features.password_login' => $passwordLogin]);

        $this->delete(route('noerd.profile.account.destroy'), ['password' => 'password', 'login_name' => $this->user->loginName()])
            ->assertSessionHasErrors($passwordLogin ? 'password' : 'login_name');

        expect($this->user->fresh())->not->toBeNull();
    })->with(['with a password' => [true], 'without a password' => [false]]);
});
