<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Noerd\Listeners\RecordLogin;
use Noerd\Models\NoerdLogin;
use Noerd\Models\NoerdUser;
use Noerd\Tests\Support\ZzConsoleUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('sign-in name', function (): void {
    it('is the e-mail address while usernames are off, whatever username was given', function (): void {
        $user = NoerdUser::factory()->create(['email' => 'Jane.Doe@example.com', 'username' => 'jane.doe']);

        expect($user->fresh()->username)->toBe('jane.doe@example.com')
            ->and($user->fresh()->email)->toBe('jane.doe@example.com')
            ->and(NoerdUser::findForLogin('jane.doe@EXAMPLE.com')?->id)->toBe($user->id)
            ->and(NoerdUser::findForLogin('jane.doe'))->toBeNull()
            ->and(NoerdUser::findForLogin(''))->toBeNull();
    });

    it('changes along with the e-mail address while usernames are off', function (): void {
        $user = NoerdUser::factory()->create(['email' => 'old@example.com']);

        $user->update(['email' => 'New@Example.com']);

        expect($user->fresh()->username)->toBe('new@example.com')
            ->and(NoerdUser::findForLogin('old@example.com'))->toBeNull()
            ->and(NoerdUser::findForLogin('new@example.com')?->id)->toBe($user->id);
    });

    it('is looked up by the username alone, also while usernames are off', function (): void {
        $user = NoerdUser::factory()->create(['email' => 'jane@example.com']);
        NoerdUser::query()->whereKey($user->id)->update(['username' => 'someone-else@example.com']);

        expect(NoerdUser::findForLogin('jane@example.com'))->toBeNull()
            ->and(NoerdUser::findForLogin('someone-else@example.com')?->id)->toBe($user->id);
    });

    it('stays the e-mail address of an account once usernames are switched on', function (): void {
        $user = NoerdUser::factory()->create(['email' => 'Jane@Example.com']);

        config(['noerd.features.username_login' => true]);

        expect(NoerdUser::findForLogin('jane@example.com')?->id)->toBe($user->id);
    });

    it('is the username of an account while usernames are on, else its address', function (): void {
        config(['noerd.features.username_login' => true]);

        $withoutUsername = NoerdUser::factory()->create(['email' => 'Sso@Example.com', 'username' => null]);
        $withUsername = NoerdUser::factory()->create(['email' => 'anna@example.com', 'username' => 'anna']);
        $withUsername->update(['email' => 'anna.new@example.com']);

        expect($withoutUsername->fresh()->username)->toBe('sso@example.com')
            ->and($withUsername->fresh()->username)->toBe('anna');
    });

    it('may be an address with characters a username must not have', function (): void {
        $user = NoerdUser::factory()->create(['email' => "o'brien@example.com"]);

        expect($user->fresh()->username)->toBe("o'brien@example.com");
    });

    it('is the username alone while usernames are on, also one in the form of an address', function (): void {
        config(['noerd.features.username_login' => true]);

        $plain = NoerdUser::factory()->create(['email' => 'plain@example.com', 'username' => 'm.muster']);
        $addressLike = NoerdUser::factory()->create(['email' => null, 'username' => 'Jane@Example.com']);

        expect(NoerdUser::findForLogin('M.Muster')?->id)->toBe($plain->id)
            ->and(NoerdUser::findForLogin(' jane@example.COM ')?->id)->toBe($addressLike->id)
            ->and(NoerdUser::findForLogin('plain@example.com'))->toBeNull()
            ->and(NoerdUser::findForLogin(''))->toBeNull();
    });

    it('belongs to the account whose username it is, not to the one whose address it is', function (): void {
        config(['noerd.features.username_login' => true]);

        $byAddress = NoerdUser::factory()->create(['email' => 'shared@example.com', 'username' => 'anna']);
        $byUsername = NoerdUser::factory()->create(['email' => 'other@example.com', 'username' => 'shared@example.com']);

        expect(NoerdUser::findForLogin('shared@example.com')?->id)->toBe($byUsername->id)
            ->and(NoerdUser::findByEmail('shared@example.com')?->id)->toBe($byAddress->id);
    });

    it('is required, and a username has no spaces', function (): void {
        config(['noerd.features.username_login' => true]);

        expect(fn() => NoerdUser::factory()->create(['email' => null, 'username' => null]))->toThrow(InvalidArgumentException::class)
            ->and(fn() => NoerdUser::factory()->create(['username' => 'jane doe']))->toThrow(InvalidArgumentException::class);
    });
});

it('saves an account of a host model whose table has no username column', function (): void {
    Schema::create('zz_console_users', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->string('email')->unique();
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    $user = ZzConsoleUser::query()->create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password']);

    $user->update(['name' => 'Renamed']);

    expect($user->fresh()->name)->toBe('Renamed')
        ->and($user->getAttributes())->not->toHaveKey('username');
});

it('neither writes nor demands a sign-in name an account loaded in part does not hold', function (): void {
    config(['noerd.features.username_login' => true]);
    $user = NoerdUser::factory()->create(['username' => 'm.muster']);

    $partial = NoerdUser::query()->select(['id', 'name'])->findOrFail($user->id);
    $partial->update(['name' => 'Renamed']);

    expect($partial->getAttributes())->not->toHaveKeys(['email', 'username'])
        ->and($user->fresh()->username)->toBe('m.muster')
        ->and($user->fresh()->name)->toBe('Renamed');
});

it('stores an e-mail address in lower case and finds the account by any spelling', function (): void {
    $user = NoerdUser::factory()->create(['email' => 'Ada.King@Example.com']);

    expect($user->fresh()->email)->toBe('ada.king@example.com')
        ->and(NoerdUser::findByEmail(' ADA.king@example.com')?->is($user))->toBeTrue()
        ->and(fn() => NoerdUser::factory()->create(['email' => 'ADA.KING@example.com', 'username' => 'zz-other']))->toThrow(UniqueConstraintViolationException::class);
});

describe('login log', function (): void {
    it('records a sign-in', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create();

        $this->post(route('noerd.login.store'), ['login' => $user->email, 'password' => 'password', 'remember' => true])->assertRedirect();

        $login = NoerdLogin::query()->where('user_id', $user->id)->sole();

        expect($login->impersonated_by_id)->toBeNull()
            ->and($login->remember)->toBeTrue()
            ->and($login->created_at)->not->toBeNull();
    });

    it('marks an impersonated login with the person behind it', function (): void {
        $admin = NoerdUser::factory()->create();
        $user = NoerdUser::factory()->create();
        session(['impersonating_from' => $admin->id]);

        (new RecordLogin())->handle(new Login('noerd', $user, false));

        expect(NoerdLogin::query()->where('user_id', $user->id)->sole()->impersonated_by_id)->toBe($admin->id);
    });

    it('ignores a login on a foreign guard', function (): void {
        $user = NoerdUser::factory()->create();

        (new RecordLogin())->handle(new Login('web', $user, false));

        expect(NoerdLogin::query()->where('user_id', $user->id)->exists())->toBeFalse();
    });

    it('goes with the account', function (): void {
        $user = NoerdUser::factory()->create();
        NoerdLogin::factory()->create(['user_id' => $user->id]);

        $user->delete();

        expect(NoerdLogin::query()->where('user_id', $user->id)->exists())->toBeFalse();
    });

    it('names the most recent login of the person themselves', function (): void {
        $user = NoerdUser::factory()->create();
        NoerdLogin::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDays(3)]);
        $latest = NoerdLogin::factory()->create(['user_id' => $user->id, 'created_at' => now()->subHour()]);
        NoerdLogin::factory()->create(['user_id' => $user->id, 'created_at' => now(), 'impersonated_by_id' => NoerdUser::factory()->create()->id]);

        expect($user->latestLogin->id)->toBe($latest->id);
    });
});
