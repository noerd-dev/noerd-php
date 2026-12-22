<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use RuntimeException;

/**
 * A custom page that does not exist on the channel, or misses the record it shows.
 */
final class CustomPageNotFoundException extends RuntimeException {}
