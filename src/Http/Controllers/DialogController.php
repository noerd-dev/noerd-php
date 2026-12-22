<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route as Router;
use Inertia\Response;
use LogicException;
use Noerd\Data\Screen;
use Noerd\Http\DialogPage;
use Noerd\Http\ResourceListing;
use Noerd\Presenters\LinkResolver;
use Noerd\Presenters\ListPresenter;
use Noerd\Resources\ResourceRegistry;

/**
 * The pages of the dialogs of a resource, for one record or the ticked rows of a list.
 *
 * @internal
 */
final class DialogController
{
    public const ANSWER = DialogPage::ANSWER;

    public const PAGE = 'noerd/Dialog';

    public function show(Request $request): Response
    {
        [$resource, $dialog, $modelId] = $this->dialogOf($request);

        return $dialog->show(
            $request,
            $modelId !== null ? [$modelId] : $this->ids($request, fn(): array => (array) $request->query('ids', [])),
            $request->getRequestUri(),
            str_replace('.', '-', (string) $request->route()?->getName()) . '-' . $request->route('dialog'),
            self::PAGE,
            $this->leaveUrl($request, $modelId),
        );
    }

    /**
     * The bulk save runs only while a list of the resource offers the dialog.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        [$resource, $dialog, $modelId] = $this->dialogOf($request);

        if ($modelId !== null) {
            return $dialog->store($request, [$modelId], $request->getRequestUri(), strict: true, leaveUrl: $this->leaveUrl($request, $modelId));
        }

        $listed = (array) $request->input('ids', $request->query('ids', []));
        $ids = $this->ids($request, fn(): array => $listed);
        abort_if(count($ids) > ResourceListing::BULK_LIMIT, 422);
        abort_unless($ids === [] || app(ListPresenter::class)->offersBulkAction(app(ResourceRegistry::class)->keyOf($resource), (string) $request->route('dialog')), 403);
        abort_unless($listed === [] || DialogPage::runsInBulk($resource, (string) $request->route('dialog')), 403);

        return $dialog->store($request, $ids, $request->getRequestUri(), strict: false, leaveUrl: $this->leaveUrl($request, null));
    }

    /**
     * The page a dialog opened as a browser page goes to once it is done: the form of its record, else the list.
     */
    private function leaveUrl(Request $request, ?string $modelId): ?string
    {
        $route = $request->route();

        if (! $route instanceof Route || ! is_string($route->getName())) {
            return null;
        }

        $base = (string) preg_replace('/\.(type-)?dialog(\.store)?$/', '', $route->getName());
        $scope = Arr::except($route->parameters(), ['modelId', 'dialog']);

        if ($modelId !== null) {
            foreach (['edit', 'show'] as $page) {
                if (Router::has("{$base}.{$page}") && ($url = LinkResolver::url("{$base}.{$page}", [...$scope, 'modelId' => $modelId])) !== null) {
                    return $url;
                }
            }
        }

        return Router::has("{$base}.index") ? LinkResolver::url("{$base}.index", $scope) : null;
    }

    /**
     * @return array{string, DialogPage, string|null}
     */
    private function dialogOf(Request $request): array
    {
        $route = $request->route() instanceof Route ? $request->route() : throw new LogicException('DialogController serves routes only.');
        $resource = Screen::fromRoute($route)?->resource;
        $name = $route->parameter('dialog');

        if ($resource === null || ! is_string($name)) {
            throw new LogicException('DialogController serves only the dialogs of a resource.');
        }

        $modelId = $route->parameter('modelId');

        return [$resource, DialogPage::find($resource, $name) ?? abort(404), is_scalar($modelId) ? (string) $modelId : null];
    }

    /**
     * @param  callable(): array<int|string, mixed>  $sent
     * @return list<string>
     */
    private function ids(Request $request, callable $sent): array
    {
        $ids = $sent();
        $ids[] = $request->query('id');

        return array_values(array_unique(array_map('strval', array_filter($ids, fn(mixed $id): bool => is_scalar($id) && (string) $id !== ''))));
    }
}
