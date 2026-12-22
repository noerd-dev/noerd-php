<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * Where the modal of a screen stands, as its YAML says with `modalPosition:`.
 *
 * @internal
 */
final class ModalPosition
{
    /**
     * @param  array<string, mixed>  $config
     * @return 'center'|'right'
     */
    public static function of(array $config): string
    {
        return ($config['modalPosition'] ?? null) === 'right' ? 'right' : 'center';
    }
}
