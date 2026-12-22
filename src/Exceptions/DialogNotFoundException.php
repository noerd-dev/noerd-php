<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use RuntimeException;

/**
 * A dialog without a resource that does not exist, or not on the channel of the call.
 */
final class DialogNotFoundException extends RuntimeException {}
