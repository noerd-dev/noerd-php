<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use LogicException;

/**
 * A record was written for another tenant than the context, or moved between tenants.
 */
final class TenantMismatchException extends LogicException
{
    public static function forCreate(string $modelClass, int $context, int $given): self
    {
        return new self("{$modelClass} of tenant {$given} was created while tenant {$context} is the context. Create it inside TenantContextService::run({$given}, …).");
    }

    public static function forMove(string $modelClass, mixed $from, mixed $to): self
    {
        return new self(sprintf('%s was moved from tenant %s to tenant %s. A record changes its tenant only inside TenantContextService::system().', $modelClass, var_export($from, true), var_export($to, true)));
    }
}
