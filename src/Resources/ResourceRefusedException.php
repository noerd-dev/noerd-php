<?php

declare(strict_types=1);

namespace Noerd\Resources;

use DomainException;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The domain refuses an allowed and valid operation, with a message for the person. An expected
 * answer (422/409), never reported to the log.
 */
final class ResourceRefusedException extends DomainException implements ShouldntReport
{
    private bool $conflict = false;

    public static function conflict(): self
    {
        $exception = new self(__('The record was changed in the meantime. Load it again and repeat your change.'));
        $exception->conflict = true;

        return $exception;
    }

    public function isConflict(): bool
    {
        return $this->conflict;
    }

    public function status(): int
    {
        return $this->conflict ? 409 : 422;
    }
}
