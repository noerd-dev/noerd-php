<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Throwable;

/**
 * A module exception whose translated message the gateway hands on as a refusal.
 */
interface RefusesResourceOperation extends Throwable {}
