<?php

declare(strict_types=1);

namespace Noerd\Enums;

/**
 * What a page registered with `Route::noerd()` shows, decided by the class behind it.
 */
enum ScreenKind: string
{
    case List = 'list';

    case Detail = 'detail';

    case Settings = 'settings';

    case Dashboard = 'dashboard';

    /** A page of a custom class (its custom YAML). */
    case Custom = 'custom';

    /** The form of a dialog without a resource (its dialog YAML). */
    case Dialog = 'dialog';
}
