<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Noerd\Data\Screen;
use Noerd\Http\ResourceForm;
use Noerd\Http\ResourceListing;
use Noerd\Http\ScreenPage;
use Noerd\Resources\Resource;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The list and form pages of every resource of `Route::noerd()`, all through the gateway.
 *
 * @internal
 */
final class ResourceController
{
    public function index(Request $request): Response|RedirectResponse
    {
        $list = $this->list($request);

        if (($address = $list->keptAddress()) !== null) {
            return redirect($address);
        }

        return ScreenPage::render($this->screen($request), ['list' => fn(): array => $list->present(), ...$list->props()]);
    }

    public function create(Request $request): Response
    {
        $form = $this->form($request);

        return ScreenPage::render($this->screen($request), ['detail' => fn(): array => $form->create(), ...$form->props(null)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $form = $this->form($request);
        $record = $form->store();

        Inertia::flash('message', $form->message() ?? __('Saved'));

        $base = $this->screen($request)->base;

        if (! $form->mayRead()) {
            return Route::has("{$base}.create") ? redirect()->route("{$base}.create", $form->scope()) : back();
        }

        if (($page = $form->pageOf($record)) !== null) {
            return redirect($page);
        }

        return redirect()->route(Route::has("{$base}.edit") ? "{$base}.edit" : "{$base}.show", ['modelId' => $record->getKey(), ...$form->scope()]);
    }

    /**
     * The record to read: the form without inputs.
     */
    public function show(Request $request, string $modelId): Response
    {
        $form = $this->form($request);

        return ScreenPage::render($this->screen($request), ['detail' => fn(): array => $form->show($modelId), ...$form->props($modelId, readOnly: true)]);
    }

    public function edit(Request $request, string $modelId): Response
    {
        $form = $this->form($request);

        return ScreenPage::render($this->screen($request), ['detail' => fn(): array => $form->edit($modelId), ...$form->props($modelId)]);
    }

    public function update(Request $request, string $modelId): RedirectResponse
    {
        $form = $this->form($request);
        $form->update($modelId);

        Inertia::flash('message', $form->message() ?? __('Saved'));

        return redirect()->route("{$this->screen($request)->base}.edit", ['modelId' => $modelId, ...$form->scope()]);
    }

    public function destroy(Request $request, string $modelId): RedirectResponse
    {
        $form = $this->form($request);
        $index = "{$this->screen($request)->base}.index";
        // Read first: a layout may look the record up.
        $scope = $form->scope();

        Inertia::flash('message', $form->destroy($modelId) ?? __('Deleted'));

        return Route::has($index) ? redirect()->route($index, $scope) : back();
    }

    /**
     * Run an action on the selected rows of the list.
     */
    public function bulk(Request $request, string $action): RedirectResponse
    {
        return $this->list($request)->bulk($action);
    }

    /**
     * Run an action on one record.
     */
    public function action(Request $request, string $modelId, string $action): RedirectResponse
    {
        return $this->form($request)->act($modelId, $action);
    }

    /**
     * Run a lookup on one record.
     */
    public function lookup(Request $request, string $modelId, string $lookup): JsonResponse|BinaryFileResponse
    {
        return $this->form($request)->lookUp($lookup, $modelId);
    }

    /**
     * Run a lookup of the type without a record.
     */
    public function typeLookup(Request $request, string $lookup): JsonResponse|BinaryFileResponse
    {
        return $this->form($request)->lookUp($lookup);
    }

    /**
     * The values the form fills in after a field changed.
     */
    public function changed(Request $request): JsonResponse
    {
        return response()->json($this->form($request)->change());
    }

    /**
     * Sort the rows of a list by hand.
     */
    public function reorder(Request $request): RedirectResponse
    {
        return $this->list($request)->reorder();
    }

    private function list(Request $request): ResourceListing
    {
        $screen = $this->screen($request);

        return new ResourceListing((string) $screen->resource, $request, (string) $screen->base);
    }

    private function form(Request $request): ResourceForm
    {
        $screen = $this->screen($request);

        return new ResourceForm((string) $screen->resource, $request, (string) $screen->base);
    }

    private function screen(Request $request): Screen
    {
        $screen = Screen::fromRoute($request->route());

        if ($screen?->ofResource() !== true || $screen->base === null || ! is_subclass_of((string) $screen->resource, Resource::class)) {
            throw new LogicException('ResourceController serves only the list and the form of a resource registered with Route::noerd().');
        }

        return $screen;
    }
}
