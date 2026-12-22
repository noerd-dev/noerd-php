<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use Noerd\Notifications\NoerdResetPassword;
use Noerd\Services\SignInBlockerRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->blocked = NoerdUser::factory()->withExampleTenant()->create(['email' => 'zz-blocked@example.com']);
    app(SignInBlockerRegistryService::class)->register('zz.blocked', fn(NoerdUser $user): ?string => $user->is($this->blocked) ? 'Zz never signs in.' : null);
});

it('names the reason of the module that blocks the account', function (): void {
    expect($this->blocked->signInRefusal())->toBe('Zz never signs in.')
        ->and(NoerdUser::factory()->create()->signInRefusal())->toBeNull();
});

it('refuses the password login and the reset link of a blocked account', function (): void {
    Notification::fake();

    $this->from(route('noerd.login'))
        ->post(route('noerd.login.store'), ['login' => 'zz-blocked@example.com', 'password' => 'password'])
        ->assertSessionHasErrors('login');
    $this->post(route('noerd.password.email'), ['email' => 'zz-blocked@example.com']);

    expect(NoerdAuth::check())->toBeFalse();
    Notification::assertNotSentTo($this->blocked, NoerdResetPassword::class);
});

it('restores neither the session nor the remember cookie of a blocked account', function (): void {
    $provider = NoerdAuth::guard()->getProvider();

    expect($provider->retrieveById($this->blocked->id))->toBeNull()
        ->and($provider->retrieveByToken($this->blocked->id, (string) $this->blocked->remember_token))->toBeNull();
});

it('counts a blocker that fails as a refusal', function (): void {
    app(SignInBlockerRegistryService::class)->register('zz.broken', fn(): ?string => throw new RuntimeException('zz blocker failed'));

    expect(NoerdUser::factory()->create()->signInRefusal())->toBe('This account cannot sign in.');
});
