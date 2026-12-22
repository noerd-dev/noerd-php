<?php

declare(strict_types=1);

namespace Noerd\Services;

use Closure;

/**
 * The tenant the current request, job or command works in; scoped so nothing inherits it.
 */
final class TenantContextService
{
    private ?int $tenantId = null;

    private bool $system = false;

    /** @var list<array{0: int, 1: ?int, 2: bool}> */
    private array $jobStack = [];

    public static function current(): ?int
    {
        return app(self::class)->tenantId;
    }

    public static function set(?int $tenantId): void
    {
        app(self::class)->tenantId = $tenantId;
    }

    /**
     * Forget the context; keeps a test process as fresh as production.
     */
    public static function reset(): void
    {
        $context = app(self::class);
        $context->tenantId = null;
        $context->system = false;
        $context->jobStack = [];
    }

    public static function isSystem(): bool
    {
        return app(self::class)->system;
    }

    /**
     * Run the callback in the given tenant and restore the previous context.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function run(int $tenantId, Closure $callback): mixed
    {
        $context = app(self::class);
        [$tenantBefore, $systemBefore] = [$context->tenantId, $context->system];

        $context->tenantId = $tenantId;
        $context->system = false;

        try {
            return $callback();
        } finally {
            [$context->tenantId, $context->system] = [$tenantBefore, $systemBefore];
        }
    }

    /**
     * Make the dispatcher's tenant, or its system mode, the context while the queued job runs.
     */
    public static function enterJob(int $jobKey, ?int $tenantId, bool $system = false): void
    {
        $context = app(self::class);
        $context->jobStack[] = [$jobKey, $context->tenantId, $context->system];

        if ($system) {
            $context->tenantId = null;
            $context->system = true;
        } elseif ($tenantId !== null) {
            $context->tenantId = $tenantId;
            $context->system = false;
        }
    }

    /**
     * Restore the context the ended job replaced.
     */
    public static function leaveJob(int $jobKey): void
    {
        $context = app(self::class);
        $frame = end($context->jobStack);

        // A failing sync job reports its end twice: pop only its own frame.
        if ($frame === false || $frame[0] !== $jobKey) {
            return;
        }

        array_pop($context->jobStack);
        [, $context->tenantId, $context->system] = $frame;
    }

    /**
     * Run the callback across all tenants and restore the previous context.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function system(Closure $callback): mixed
    {
        $context = app(self::class);
        $systemBefore = $context->system;

        $context->system = true;

        try {
            return $callback();
        } finally {
            $context->system = $systemBefore;
        }
    }
}
