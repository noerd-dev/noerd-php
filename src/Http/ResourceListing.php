<?php

declare(strict_types=1);

namespace Noerd\Http;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Noerd\Helpers\FollowUrl;
use Noerd\Helpers\ListState;
use Noerd\Http\Concerns\WorksOnResource;
use Noerd\Presenters\LinkResolver;
use Noerd\Presenters\ListPresenter;
use Noerd\Resources\Action;
use Noerd\Resources\Answer;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceExport;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Resources\ResourceList;
use Noerd\Resources\ResourceListResolver;

/**
 * The list of a resource on the screen: its page, its records and its bulk actions.
 *
 * @internal
 */
final class ResourceListing
{
    use WorksOnResource;

    public const BULK_LIMIT = 500;

    public const REORDER_LIMIT = 1000;

    /**
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $this->assertOnScreen();

        $scope = $this->scope();

        return app(ListPresenter::class)->present($this->resource, $this->request->query(), [
            'scope' => $scope,
            'embedded' => Frame::kind($this->request) === Frame::EMBED,
            'values' => $scope,
            'route' => $this->route,
        ]);
    }

    /**
     * The address with the state the person left the list in, null while this one is to be shown.
     */
    public function keptAddress(): ?string
    {
        // A picker, a frame and the list of one record start the way they are asked for.
        if (! $this->request->isMethodSafe() || Frame::active($this->request) || $this->request->query('select') !== null || $this->scope() !== []) {
            return null;
        }

        $query = $this->request->query();
        $state = ListState::follow($this->request, "{$this->resource}:{$this->route}", $query);

        return $state === [] ? null : LinkResolver::url("{$this->route}.index", [...$query, ...$state]);
    }

    /**
     * What the resource adds to the page of the list.
     *
     * @return array<string, mixed>
     */
    public function props(): array
    {
        return $this->definition()->listProps($this->request->query());
    }

    public function records(): ResourceExport
    {
        $this->assertOnScreen();

        return app(ListPresenter::class)->records($this->resource, $this->request->query(), ['scope' => $this->scope()]);
    }

    public function bulk(string $action): RedirectResponse
    {
        $this->assertOnScreen();

        $ids = array_values(array_unique(array_map('strval', array_filter((array) $this->request->input('ids', []), 'is_scalar'))));
        abort_if(count($ids) > self::BULK_LIMIT, 422);

        abort_if(DialogPage::find($this->resource, $action) !== null, 404);

        if ($ids === [] && ($direct = $this->recordlessDirect($action)) !== null) {
            return $direct;
        }

        abort_if($ids === [], 422);

        // A list that never offered the action cannot be asked for it.
        abort_unless(app(ListPresenter::class)->offersBulkAction($this->resource, $action, $this->request->query()), 403);

        $gateway = $this->gateway();
        $context = $this->contextOf(null);

        if ($action === ResourceList::DELETE_SELECTED) {
            return $this->answer($this->each($ids, fn(string $id) => $gateway->delete($this->resource, $context, $id), __('Deleted')));
        }

        abort_unless($this->resourceOffers($action), 404);
        abort_unless(DialogPage::runsInBulk($this->resource, $action), 403);

        return $this->answer($this->each(
            $ids,
            fn(string $id) => $gateway->act($this->resource, $action, $context, $id),
            function (array $answers): string {
                $this->flashDownloads($answers);

                return Answer::textOf($answers) ?? __('Done');
            },
        ));
    }

    /**
     * Put the rows of a page into the order sent: an update of the `reorder:` field for every record that moved.
     */
    public function reorder(): RedirectResponse
    {
        $this->assertOnScreen();

        $field = $this->listYaml()['reorder'] ?? null;
        abort_unless(is_string($field), 404);

        $ids = array_values(array_unique(array_map('strval', array_filter((array) $this->request->input('ids', []), 'is_scalar'))));
        abort_if($ids === [] || count($ids) > ListPresenter::MAX_PER_PAGE, 422);

        $query = $this->gateway()->query($this->resource, $this->contextOf(null), filters: $this->scope());
        $model = $query->getModel();
        $stored = $query->reorder()->orderBy($model->qualifyColumn($field))->orderBy($model->getQualifiedKeyName())
            ->limit(self::REORDER_LIMIT + 1)->pluck($model->qualifyColumn($field), $model->getQualifiedKeyName())->all();
        abort_if(count($stored) > self::REORDER_LIMIT || array_diff($ids, array_map('strval', array_keys($stored))) !== [], 422);

        $moved = $ids;
        $order = [];

        foreach (array_keys($stored) as $id) {
            $order[] = in_array((string) $id, $ids, true) ? (string) array_shift($moved) : (string) $id;
        }

        $numbers = array_values($stored);

        if (in_array(null, $numbers, true) || count(array_unique($numbers)) !== count($numbers)) {
            $numbers = range(1, count($order));
        }

        $context = $this->contextOf(null);

        DB::transaction(function () use ($order, $numbers, $stored, $context, $field): void {
            foreach ($order as $position => $id) {
                if ((string) $stored[$id] !== (string) $numbers[$position]) {
                    $this->gateway()->update($this->resource, $context, $id, [$field => (int) $numbers[$position]]);
                }
            }
        });

        return back();
    }

    /**
     * A direct action without a record, or null when the resource offers none.
     */
    private function recordlessDirect(string $action): ?RedirectResponse
    {
        $class = DialogPage::stepOf($this->resource, $action);

        if ($class === null || $class->needsRecord() || ! $this->resourceOffers($action)) {
            return null;
        }

        $answer = $this->gateway()->act($this->resource, $action, $this->contextOf(null), null);
        $message = $answer->text() ?? __('Done.');
        $this->flashDownloads([$answer]);

        if (($url = FollowUrl::of([$answer])) !== null) {
            Inertia::flash('message', $message);

            return redirect($url);
        }

        return $this->answer($message);
    }

    private function assertOnScreen(): void
    {
        abort_if($this->definition()->opensList(ResourceContext::SCREEN) === false, 404);
    }

    /**
     * @return list<string>
     */
    private function yamlScopes(): array
    {
        return array_values(array_unique([...ResourceLayoutResolver::scopes($this->listYaml()), ...ResourceLayoutResolver::scopes($this->viewYaml())]));
    }

    /**
     * The YAML of the view the address names (`?view=`); empty for the default or a view the list has not.
     *
     * @return array<string, mixed>
     */
    private function viewYaml(): array
    {
        $view = $this->request->query('view');

        if (! is_string($view) || $view === '' || $view === ResourceListResolver::DEFAULT_VIEW) {
            return [];
        }

        try {
            return app(ResourceListResolver::class)->config($this->definition(), ResourceContext::screen(), $view) ?? [];
        } catch (ValidationException) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function listYaml(): array
    {
        return app(ResourceListResolver::class)->config($this->definition(), ResourceContext::screen()) ?? [];
    }

    /**
     * Run $work on every record; a refused one does not stop the rest.
     *
     * @param  list<string>  $ids
     * @param  Closure(string): mixed  $work
     * @param  string|Closure(list<mixed>): string  $done
     */
    private function each(array $ids, Closure $work, string|Closure $done): string
    {
        $answers = RecordBatch::run($ids, $work);

        return is_string($done) ? $done : $done($answers);
    }
}
