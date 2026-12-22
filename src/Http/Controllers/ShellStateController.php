<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Noerd\Helpers\ShellState;

/**
 * Stores the layout preferences of the session, so the next page starts the same way.
 *
 * @internal
 */
final class ShellStateController
{
    public function __invoke(Request $request): Response
    {
        $state = $request->validate([
            'sidebar' => ['sometimes', 'boolean'],
            'appbar' => ['sometimes', 'boolean'],
            'block' => ['sometimes', 'array:title,visible'],
            'block.title' => ['required_with:block', 'string', 'max:255'],
            'block.visible' => ['required_with:block', 'boolean'],
        ]);

        if (array_key_exists('sidebar', $state)) {
            ShellState::setSidebarVisible((bool) $state['sidebar']);
        }

        if (array_key_exists('appbar', $state)) {
            ShellState::setAppBarVisible((bool) $state['appbar']);
        }

        if (isset($state['block'])) {
            ShellState::setBlockMenuVisible($state['block']['title'], (bool) $state['block']['visible']);
        }

        return response()->noContent();
    }
}
