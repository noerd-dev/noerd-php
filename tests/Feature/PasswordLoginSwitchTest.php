<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('honors a remember cookie only while the password login is on', function (): void {
    $user = NoerdUser::factory()->create(['remember_token' => 'zz-remember-token']);
    $provider = NoerdAuth::guard()->getProvider();

    expect($provider->retrieveByToken($user->id, 'zz-remember-token')?->getAuthIdentifier())->toBe($user->id);

    config(['noerd.features.password_login' => false]);

    expect($provider->retrieveByToken($user->id, 'zz-remember-token'))->toBeNull();
});

it('has no way to a new password while the password login is off', function (): void {
    config(['noerd.features.password_login' => false]);

    $this->get(route('noerd.password.request'))->assertNotFound();
    $this->post(route('noerd.password.email'), ['email' => 'ada@example.com'])->assertNotFound();
    $this->get(route('noerd.password.reset', ['token' => 'zz']))->assertNotFound();
    $this->post(route('noerd.password.update'), ['token' => 'zz', 'email' => 'ada@example.com', 'password' => 'A-long-password-1', 'password_confirmation' => 'A-long-password-1'])->assertNotFound();
});

it('takes no password while the password login is off', function (): void {
    config(['noerd.features.password_login' => false]);
    $user = NoerdUser::factory()->withExampleTenant()->create();

    $this->post(route('noerd.login.store'), ['login' => $user->email, 'password' => 'password'])->assertNotFound();

    expect(NoerdAuth::check())->toBeFalse();
});
