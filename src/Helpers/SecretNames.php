<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * Whether a name looks like it holds a secret: one secret word or two neighbouring words forming a secret pair.
 */
final class SecretNames
{
    /** @var list<string> */
    public const WORDS = [
        'password', 'passwords', 'passwd', 'pwd', 'passphrase', 'passphrases', 'secret', 'secrets', 'token', 'tokens',
        'apikey', 'apikeys', 'privatekey', 'privatekeys', 'secretkey', 'secretkeys', 'salt', 'credential', 'credentials',
        'pin', 'otp', 'authorization', 'bearer', 'dsn', 'hmac',
    ];

    /** @var list<string> */
    public const PAIRS = [
        'api_key', 'api_keys', 'private_key', 'private_keys', 'secret_key', 'secret_keys', 'access_key', 'access_keys',
        'signing_key', 'signing_keys', 'encryption_key', 'encryption_keys', 'license_key', 'license_keys',
        'password_hash', 'recovery_code', 'recovery_codes', 'database_url', 'smtp_pass',
    ];

    public const REDACTED = '[redacted]';

    /** Words after which a name counts, dates, switches or describes the secret. */
    private const ABOUT = ['count', 'limit', 'total', 'at', 'enabled', 'type'];

    /**
     * `noerd.secret_names.extra` adds words and word sequences, `noerd.secret_names.except` names that are no secret.
     */
    public static function matches(string $name): bool
    {
        $words = self::words($name);
        $joined = implode('_', $words);

        if (in_array($joined, self::configured('except'), true)) {
            return false;
        }

        foreach (self::configured('extra') as $extra) {
            if ($extra !== '' && str_contains("_{$joined}_", "_{$extra}_")) {
                return true;
            }
        }

        if (in_array(end($words), self::ABOUT, true)) {
            return false;
        }

        foreach ($words as $index => $word) {
            if (in_array($word, self::WORDS, true)) {
                return true;
            }

            if (isset($words[$index + 1]) && in_array($word . '_' . $words[$index + 1], self::PAIRS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Blank every entry whose key looks secret or is one of `$names`, at any depth.
     *
     * @param  list<string>  $names
     */
    public static function redact(mixed $value, array $names = []): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $entry) {
            $secret = is_string($key) && (in_array($key, $names, true) || self::matches($key));
            $value[$key] = $secret && $entry !== null && $entry !== '' ? self::REDACTED : self::redact($entry, $names);
        }

        return $value;
    }

    /**
     * @param  'extra'|'except'  $key
     * @return list<string>
     */
    private static function configured(string $key): array
    {
        $names = config("noerd.secret_names.{$key}", []);

        return is_array($names) ? array_values(array_map(fn(mixed $name): string => implode('_', self::words((string) $name)), array_filter($names, 'is_string'))) : [];
    }

    /**
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $snake = mb_strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name));

        return array_values(array_filter(preg_split('/[^a-z0-9]+/', $snake) ?: [], fn(string $word): bool => $word !== ''));
    }
}
