<?php

declare(strict_types=1);

namespace Noerd\Http;

use Inertia\Inertia;
use Inertia\Response;
use Noerd\Data\Screen;

/**
 * Renders the page of a screen and names its kind, by which the frontend draws a page without a file of its own.
 *
 * @internal
 */
final class ScreenPage
{
    public const KIND = 'screen';

    /**
     * @param  array<string, mixed>  $props
     */
    public static function render(Screen $screen, array $props): Response
    {
        return Inertia::render($screen->page, [self::KIND => Inertia::always($screen->kind->value), ...$props]);
    }
}
