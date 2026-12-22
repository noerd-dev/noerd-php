<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use LogicException;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\TenantStartPage;
use Noerd\Http\DialogPage;
use Noerd\Resources\Dialog;

/**
 * The page of a dialog without a resource that a `Route::noerd()` line serves.
 *
 * @internal
 */
final class StandaloneDialogController
{
    public function show(Request $request): Response
    {
        return $this->dialogOf($request)->show($request, [], $request->getRequestUri(), str_replace('.', '-', (string) $request->route()?->getName()), DialogController::PAGE, $this->leaveUrl());
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        return $this->dialogOf($request)->store($request, [], $request->getRequestUri(), strict: true, leaveUrl: $this->leaveUrl());
    }

    /**
     * It has no record and no list to go back to.
     */
    private function leaveUrl(): string
    {
        return TenantStartPage::url(TenantHelper::requireTenantId());
    }

    private function dialogOf(Request $request): DialogPage
    {
        $screen = Screen::fromRoute($request->route());

        if ($screen?->kind !== ScreenKind::Dialog || ! is_subclass_of((string) $screen->owner, Dialog::class)) {
            throw new LogicException('StandaloneDialogController serves only the dialogs without a resource of Route::noerd().');
        }

        return DialogPage::standalone($screen->owner::name()) ?? abort(404);
    }
}
