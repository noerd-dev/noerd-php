<?php

declare(strict_types=1);

namespace Noerd\Enums;

/**
 * Whether a person may use a screen and, if not, why.
 */
enum ScreenAccessVerdict: string
{
    case Allowed = 'allowed';

    /** The screen names no rule (`apps:` / `access:`): open to nobody. */
    case Missing = 'missing';

    /** No person, or no member of the tenant. */
    case NotMember = 'not_member';

    case NotAdmin = 'not_admin';

    case AppNotAssigned = 'app_not_assigned';

    case AppAccessDenied = 'app_access_denied';

    public function allowed(): bool
    {
        return $this === self::Allowed;
    }
}
