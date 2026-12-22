<?php

declare(strict_types=1);

namespace Noerd\Services;

use Closure;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Request-scoped memos of static helpers; bound scoped, so Octane requests and queued jobs never share them.
 */
final class RequestStateService
{
    /** The tables memberships, profiles and assigned apps are read from: a write to one forgets what was remembered. */
    public const array REMEMBERED_TABLES = ['noerd_tenant_user', 'noerd_tenant_app', 'noerd_tenants', 'noerd_apps'];

    /** @var array<string, array<array-key, mixed>> */
    private array $buckets = [];

    /** @var array<string, mixed> */
    private array $remembered = [];

    private bool $checksManyPeople = false;

    /**
     * @return array<array-key, mixed>
     */
    public static function &bucket(string $name): array
    {
        $state = app(self::class);
        $state->buckets[$name] ??= [];

        return $state->buckets[$name];
    }

    /**
     * Checks of many people in a row: a tenant's memberships are read once for all of them.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function rememberingPeople(Closure $callback): mixed
    {
        $state = app(self::class);
        $before = $state->checksManyPeople;
        $state->checksManyPeople = true;

        try {
            return $callback();
        } finally {
            $state->checksManyPeople = $before;
        }
    }

    public static function checksManyPeople(): bool
    {
        return app(self::class)->checksManyPeople;
    }

    /**
     * The value of the key, read once per request or job until a write to one of the `REMEMBERED_TABLES` forgets it.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $read
     * @return TValue
     */
    public static function remember(string $key, Closure $read): mixed
    {
        $state = app(self::class);

        if (! array_key_exists($key, $state->remembered)) {
            $value = $read();
            $state->remembered[$key] = $value;
        }

        return $state->remembered[$key];
    }

    /**
     * Forgets the remembered values when the statement changed one of the `REMEMBERED_TABLES`.
     */
    public static function forgetAfterWrite(QueryExecuted $query): void
    {
        $sql = mb_strtolower(mb_ltrim($query->sql));

        if (str_starts_with($sql, 'select') || ! app()->resolved(self::class)) {
            return;
        }

        foreach (self::REMEMBERED_TABLES as $table) {
            if (str_contains($sql, $table)) {
                self::forgetRemembered();

                return;
            }
        }
    }

    /**
     * A rolled back transaction may have taken back a membership the memo already holds.
     */
    public static function forgetRemembered(): void
    {
        if (app()->resolved(self::class)) {
            app(self::class)->remembered = [];
        }
    }

    public static function forget(string $name): void
    {
        unset(app(self::class)->buckets[$name]);
    }
}
