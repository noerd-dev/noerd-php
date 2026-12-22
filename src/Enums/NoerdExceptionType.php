<?php

declare(strict_types=1);

namespace Noerd\Enums;

/**
 * The failure kinds NoerdException reports; the error page branches on the values.
 */
enum NoerdExceptionType: string
{
    case AppNotAssigned = 'app_not_assigned';

    case AppAccessDenied = 'app_access_denied';
}
