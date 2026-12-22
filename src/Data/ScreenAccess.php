<?php

declare(strict_types=1);

namespace Noerd\Data;

/**
 * Who may use a screen, by `apps:` and/or `access:` of its YAML; a YAML naming neither is open to nobody.
 *
 * @internal
 */
final readonly class ScreenAccess
{
    public const KEY_APPS = 'apps';

    public const KEY_ACCESS = 'access';

    public const ADMIN = 'admin';

    public const MEMBERS = 'members';

    public const PROFILE = 'profile';

    /**
     * @param  list<string>  $apps
     */
    private function __construct(
        public array $apps = [],
        public bool $admin = false,
        public bool $members = false,
        public bool $profile = false,
    ) {}

    /**
     * The rule of a YAML, or null when it has no valid one.
     *
     * @param  array<mixed>  $config
     */
    public static function of(array $config): ?self
    {
        if (self::problem($config) !== null) {
            return null;
        }

        $apps = array_values(array_unique(array_map(fn(string $app): string => mb_strtoupper(mb_trim($app)), $config[self::KEY_APPS] ?? [])));
        sort($apps);
        $access = $config[self::KEY_ACCESS] ?? null;

        return new self($apps, admin: $access === self::ADMIN, members: $access === self::MEMBERS, profile: $access === self::PROFILE);
    }

    /**
     * @param  array<mixed>  $config
     */
    public static function namedIn(array $config): bool
    {
        return array_key_exists(self::KEY_APPS, $config) || array_key_exists(self::KEY_ACCESS, $config);
    }

    /**
     * @param  array<mixed>  $config
     * @return array{key: string, message: string}|null
     */
    public static function problem(array $config): ?array
    {
        if (! self::namedIn($config)) {
            return ['key' => self::KEY_APPS, 'message' => 'The screen names neither `apps:` nor `access:`: say who may use it. Without one it is open to nobody, on every channel.'];
        }

        $apps = $config[self::KEY_APPS] ?? null;

        if (array_key_exists(self::KEY_APPS, $config) && (! is_array($apps) || $apps === [] || ! array_is_list($apps)
            || array_filter($apps, fn(mixed $app): bool => ! is_string($app) || mb_trim($app) === '') !== [])) {
            return ['key' => self::KEY_APPS, 'message' => '`apps:` is a list of app names.'];
        }

        $access = $config[self::KEY_ACCESS] ?? null;

        if (array_key_exists(self::KEY_ACCESS, $config) && ! in_array($access, [self::ADMIN, self::MEMBERS, self::PROFILE], true)) {
            return ['key' => self::KEY_ACCESS, 'message' => '`access:` is `admin`, `members` or `profile`.'];
        }

        if ($apps !== null && $access === self::PROFILE) {
            return ['key' => self::KEY_ACCESS, 'message' => '`access: profile` is a page of the person\'s own account: it takes no `apps:`.'];
        }

        if ($apps !== null && $access === self::MEMBERS) {
            return ['key' => self::KEY_ACCESS, 'message' => '`access: members` opens the screen to every member, `apps:` narrows it: name one of them.'];
        }

        return null;
    }
}
