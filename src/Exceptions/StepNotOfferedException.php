<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use InvalidArgumentException;

/**
 * A resource that offers no such action, lookup or field: the REST API answers 404.
 */
final class StepNotOfferedException extends InvalidArgumentException {}
