<?php

declare(strict_types=1);

namespace Noerd\Data;

use Noerd\Models\NoerdUser;

/**
 * Who a request acts as: the noerd user of the guard, the tenant of its context and its language; null leaves each as it is.
 */
final readonly class ActingUser
{
    public function __construct(
        public ?NoerdUser $user = null,
        public ?int $tenantId = null,
        public ?string $locale = null,
    ) {}
}
