<?php

declare(strict_types=1);

use Noerd\Helpers\SecretNames;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('knows a secret-looking name by its words', function (string $name): void {
    expect(SecretNames::matches($name))->toBeTrue();
})->with([
    'password', 'passwords', 'smtp_password', 'smtp_pass', 'db_pwd', 'password_hash', 'pin', 'otp', 'recovery_codes', 'credentials',
    'secrets', 'clientSecret', 'webhook_secret', 'hmac', 'webhook_hmac',
    'api_token', 'access_tokens', 'bearer_token', 'remember_token', 'authorization', 'Authorization',
    'apikey', 'apikeys', 'apiKey', 'api_keys', 'x-api-key', 'private_key', 'private_keys', 'privatekey', 'secretkey', 'signing_keys',
    'sentry_dsn', 'database_url',
]);

it('leaves names alone that only contain such a word', function (string $name): void {
    expect(SecretNames::matches($name))->toBeFalse();
})->with([
    'file_hash', 'content_hash', 'system_key', 'profile_key', 'element_key', 'keyword', 'tokenizer', 'shipping', 'is_pinned', 'iban',
    'token_count', 'max_token_limit', 'token_expires_at', 'token_type', 'otp_enabled', 'password_reset_at', 'database', 'smtp_host',
]);

it('takes further secret names and exceptions from the config', function (): void {
    config()->set('noerd.secret_names.extra', ['iban', 'customerNumber']);
    config()->set('noerd.secret_names.except', ['pin']);

    expect(SecretNames::matches('iban'))->toBeTrue()
        ->and(SecretNames::matches('payout_iban'))->toBeTrue()
        ->and(SecretNames::matches('customer_number'))->toBeTrue()
        ->and(SecretNames::matches('number'))->toBeFalse()
        ->and(SecretNames::matches('pin'))->toBeFalse()
        ->and(SecretNames::matches('card_pin'))->toBeTrue();
});

it('blanks the values under secret names at any depth and keeps empty ones', function (): void {
    expect(SecretNames::redact(['name' => 'Ada', 'password' => 'x', 'smtp' => ['api_key' => 'k', 'host' => 'h'], 'token' => '']))
        ->toBe(['name' => 'Ada', 'password' => '[redacted]', 'smtp' => ['api_key' => '[redacted]', 'host' => 'h'], 'token' => '']);
});
