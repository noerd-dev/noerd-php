<?php

declare(strict_types=1);

namespace Noerd\Http;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Noerd\Helpers\FollowUrl;
use Noerd\Http\Concerns\WorksOnResource;
use Noerd\Presenters\DetailPresenter;
use Noerd\Presenters\LinkResolver;
use Noerd\Presenters\ListPresenter;
use Noerd\Resources\Download;
use Noerd\Resources\Operation;
use Noerd\Resources\RecordAnswer;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Resources\ResourceListResolver;
use Noerd\Resources\ResourceLookup;
use Noerd\Services\RelationFieldRegistryService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The form of a resource on the screen; every read and write goes through the gateway.
 *
 * @internal
 */
final class ResourceForm
{
    use WorksOnResource;

    /** @var array<string, mixed>|null */
    private ?array $resolved = null;

    private ?string $message = null;

    /**
     * @return array{values: object, relations?: array<string, array<string, mixed>>}
     */
    public function change(): array
    {
        $this->assertOnScreen();

        $field = (string) $this->request->input('field');
        $handler = $this->definition()->reactions()[$field] ?? null;
        abort_if($handler === null, 404);

        $modelId = $this->request->filled('modelId') ? (string) $this->request->input('modelId') : null;
        $context = $this->context();

        if ($modelId !== null) {
            // Refuses a record of another tenant or one the person may not read.
            $record = $this->gateway()->get($this->resource, $context, $modelId);
        }

        abort_unless(DetailPresenter::offers($this->definition(), $modelId === null ? Operation::Create : Operation::Update, $context), 403);

        $answer = $handler([...$this->input(), ...$this->scope()], $record ?? null);
        $values = [];

        foreach (app(DetailPresenter::class)->writableFields($this->fields()) as $name) {
            if (array_key_exists($name, $answer) || data_get($answer, $name, $this) !== $this) {
                $values[$name] = $answer[$name] ?? data_get($answer, $name);
            }
        }

        $relations = app(RelationFieldRegistryService::class)->named($this->fields(), $values);

        return ['values' => (object) $values, ...($relations === [] ? [] : ['relations' => $relations])];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(): array
    {
        // A resource whose records are only read has no empty form to show.
        abort_unless(in_array(Operation::Create, $this->definition()->operations(), true), 404);
        abort_unless($this->definition()->permittedFor(Operation::Create, $this->context()), 403);

        return $this->detail(null, false);
    }

    /**
     * @return array<string, mixed>
     */
    public function edit(string $modelId): array
    {
        return $this->detail($modelId, false);
    }

    /**
     * The record to read: the same YAML, no inputs.
     *
     * @return array<string, mixed>
     */
    public function show(string $modelId): array
    {
        return $this->detail($modelId, true);
    }

    /**
     * The values the form sent for the fields its layout shows.
     *
     * @return array<string, mixed>
     */
    public function input(): array
    {
        $sent = $this->request->input('record');
        $sent = is_array($sent) ? $sent : [];
        $data = [];

        foreach (app(DetailPresenter::class)->writableFields($this->fields()) as $name) {
            if (data_get($sent, $name, $this) !== $this) {
                data_set($data, $name, data_get($sent, $name));
            }
        }

        return $data;
    }

    public function store(): Model
    {
        $this->assertOnScreen();

        $record = $this->gateway()->create($this->resource, $this->context(), [...$this->input(), ...$this->scope()]);
        $this->carryAnswer($record);

        return $record;
    }

    public function update(string $modelId): Model
    {
        $this->assertOnScreen();

        $data = $this->input();

        if ($this->request->filled('version')) {
            $data[ResourceGateway::VERSION] = (string) $this->request->input('version');
        }

        $record = $this->gateway()->update($this->resource, $this->context(), $modelId, $data);
        $this->carryAnswer($record);

        return $record;
    }

    /**
     * What the resource says about the last write.
     */
    public function message(): ?string
    {
        return $this->message;
    }

    public function mayRead(): bool
    {
        return $this->gateway()->mayRead($this->resource, $this->context());
    }

    /**
     * Where a created record leads when its list names a page of its own for it.
     */
    public function pageOf(Model $record): ?string
    {
        $config = app(ResourceListResolver::class)->config($this->definition(), ResourceContext::screen());

        return $config === null ? null : app(ListPresenter::class)->recordTarget($config, [...$this->gateway()->read($this->resource, $this->context(), $record->getKey()), 'id' => $record->getKey()]);
    }

    /**
     * What the resource adds to the page of the form.
     *
     * @return array<string, mixed>
     */
    public function props(?string $modelId, bool $readOnly = false): array
    {
        $record = $modelId === null ? null : $this->gateway()->get($this->resource, $this->context(), $modelId);

        return $this->definition()->detailProps($record, $this->request->query(), $readOnly);
    }

    /**
     * The message of the resource about the deletion, if it gave one.
     */
    public function destroy(string $modelId): ?string
    {
        $this->assertOnScreen();

        $answer = $this->gateway()->delete($this->resource, $this->context(), $modelId);

        return $answer['message'] ?? null;
    }

    public function lookUp(string $lookup, ?string $modelId = null): JsonResponse|BinaryFileResponse
    {
        $parameters = $this->request->query();
        unset($parameters['modelId'], $parameters['lookup']);

        $offered = array_filter($this->gateway()->lookups($this->resource, $this->context()), fn(ResourceLookup $offer): bool => $offer->name === $lookup);
        abort_if($offered === [], 404);

        $value = $this->gateway()->lookup($this->resource, $lookup, $this->context(), $modelId, $parameters);

        return $value instanceof Download ? $value->response() : response()->json(['data' => $value]);
    }

    public function act(string $modelId, string $action): RedirectResponse
    {
        // A dialog is saved on its own route.
        abort_if(DialogPage::find($this->resource, $action) !== null, 404);

        $context = $this->context();
        abort_unless($this->resourceOffers($action, $context), 404);

        $answer = $this->gateway()->act($this->resource, $action, $context, $modelId);
        $message = $answer->text();
        $this->flashDownloads([$answer]);

        if (($url = FollowUrl::of([$answer])) !== null) {
            if ($message !== null) {
                Inertia::flash('message', $message);
            }

            return redirect($url);
        }

        return $this->answer($message);
    }

    public function context(): ResourceContext
    {
        return $this->contextOf($this->resolvedLayout());
    }

    private function assertOnScreen(): void
    {
        abort_if($this->definition()->opensDetail(ResourceContext::SCREEN) === false, 404);
    }

    private function carryAnswer(Model $record): void
    {
        $answer = $this->gateway()->answerOf($record);
        $this->message = $answer['message'] ?? null;

        // A plain message is the flash of the save; only lines need a place on the form.
        if ($answer !== null && $answer['lines'] !== [] && $this->request->hasSession()) {
            $this->message = null;
            $this->request->session()->flash(RecordAnswer::SESSION, $answer);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(?string $modelId, bool $readOnly): array
    {
        $this->assertOnScreen();

        $context = $this->context();
        $scope = $this->scope();

        $record = $modelId === null
            ? [...$this->definition()->defaults([...$this->request->query(), ...$scope]), ...$scope]
            : $this->gateway()->read($this->resource, $context, $modelId);

        $detail = app(DetailPresenter::class)->present(
            $this->definition(),
            $context,
            $this->resolvedLayout(),
            $record,
            $modelId,
            $this->urls($modelId, $scope, $readOnly),
            $readOnly,
            $modelId === null ? null : fn(): Model => $this->gateway()->get($this->resource, $context, $modelId),
        );

        $detail['answer'] = $readOnly ? null : $this->request->session()->pull(RecordAnswer::SESSION);

        $detail['form']['watch'] = $readOnly ? [] : array_keys($this->definition()->reactions());
        $detail['urls']['change'] = $detail['form']['watch'] === [] ? null : LinkResolver::url("{$this->route}.changed", $scope);

        return $detail;
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return array{action?: string|null, save: string|null, destroy: string|null, index: string|null}
     */
    private function urls(?string $modelId, array $scope, bool $readOnly): array
    {
        $record = ['modelId' => $modelId, ...$scope];

        return [
            'base' => $this->route,
            'action' => $readOnly || $modelId === null ? null : LinkResolver::url("{$this->route}.action", ['modelId' => $modelId, 'action' => ':action', ...$scope]),
            'dialog' => $readOnly || $modelId === null ? null : LinkResolver::url("{$this->route}.dialog", ['modelId' => $modelId, 'dialog' => ':dialog', ...$scope]),
            'save' => match (true) {
                $readOnly => null,
                $modelId === null => LinkResolver::url("{$this->route}.store", $scope),
                default => LinkResolver::url("{$this->route}.update", $record),
            },
            'destroy' => $readOnly || $modelId === null ? null : LinkResolver::url("{$this->route}.destroy", $record),
            'index' => LinkResolver::url("{$this->route}.index", $scope),
        ];
    }

    /**
     * @return list<string>
     */
    private function yamlScopes(): array
    {
        return ResourceLayoutResolver::scopes($this->detailYaml());
    }

    /**
     * @return array<mixed>
     */
    private function fields(): array
    {
        $layout = $this->resolvedLayout();

        return is_array($layout['fields'] ?? null) ? $layout['fields'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedLayout(): array
    {
        return $this->resolved ??= $this->detailYaml();
    }
}
