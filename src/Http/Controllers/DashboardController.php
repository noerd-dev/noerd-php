<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Response;
use LogicException;
use Noerd\Dashboard\Dashboard;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;
use Noerd\Http\ScreenPage;

/**
 * @internal
 */
final class DashboardController
{
    public function __invoke(Request $request): Response
    {
        $screen = Screen::fromRoute($request->route());

        if ($screen?->kind !== ScreenKind::Dashboard || ! is_subclass_of((string) $screen->owner, Dashboard::class)) {
            throw new LogicException('DashboardController serves only the dashboards of Route::noerd().');
        }

        $dashboard = app((string) $screen->owner);

        return ScreenPage::render($screen, [
            'dashboard' => fn(): array => [
                'title' => __($dashboard->title()),
                'modalPosition' => $dashboard->modalPosition(),
                'sections' => $dashboard->present($request),
            ],
            ...$dashboard->props($request),
        ]);
    }
}
