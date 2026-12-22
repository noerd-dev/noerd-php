<?php

declare(strict_types=1);

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use Noerd\Notifications\AddedToTenantNotification;
use Noerd\Services\NoerdUserAccountService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function zzSentMailText(): string
{
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();

    return implode("\n", array_map(fn($message): string => (string) $message->getOriginalMessage()->getTextBody(), iterator_to_array($messages)));
}

afterEach(fn() => ResetPassword::createUrlUsing(null));

it('sends the reset mail in the language of the account, with the link and the expiry of its own broker', function (): void {
    ResetPassword::createUrlUsing(fn(): string => 'https://zz-host.test/reset');
    config([
        'auth.defaults.passwords' => 'users',
        'auth.passwords.users.expire' => 60,
        'auth.passwords.' . NoerdAuth::brokerName() . '.expire' => 17,
    ]);
    app()->setLocale('en');
    $user = NoerdUser::factory()->withExampleTenant()->create();
    $user->locale = 'de';

    $user->refresh()->sendPasswordResetNotification('zz-token');

    expect(zzSentMailText())
        ->toContain(__('This password reset link will expire in :count minutes.', ['count' => 17], 'de'))
        ->toContain(__('Regards,', [], 'de'))
        ->toContain(route('noerd.password.reset', ['token' => 'zz-token', 'email' => $user->email]))
        ->not->toContain('zz-host.test');
});

it('tells the previous address of a change in the language of the account', function (): void {
    app()->setLocale('en');
    $user = NoerdUser::factory()->withExampleTenant()->create(['email' => 'old@zz.test']);
    $user->locale = 'de';
    $user->refresh()->email = 'new@zz.test';

    app(NoerdUserAccountService::class)->saveAccount($user);

    expect(zzSentMailText())->toContain(__('The email address of your account was changed to :address.', ['address' => 'new@zz.test'], 'de'));
});

it('tells a person who added them to which tenant and where to sign in', function (): void {
    app()->setLocale('en');
    $user = NoerdUser::factory()->withExampleTenant()->create();
    $user->locale = 'de';

    $user->refresh()->notify(new AddedToTenantNotification('Zz Works', 'Ada Admin'));

    expect(Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getSubject())->toBe(__('You were added to :tenant', ['tenant' => 'Zz Works'], 'de'))
        ->and(zzSentMailText())
        ->toContain(__(':name added you to :tenant.', ['name' => 'Ada Admin', 'tenant' => 'Zz Works'], 'de'))
        ->toContain(route('noerd.login'));
});
