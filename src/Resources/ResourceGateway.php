<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Noerd\Http\ResourceRoutes;
use Noerd\Resources\Gateway\RecordReader;
use Noerd\Resources\Gateway\RecordWriter;
use Noerd\Resources\Gateway\ResourceCall;
use Noerd\Resources\Gateway\ResourceDescriber;
use Noerd\Resources\Gateway\StepRunner;
use Noerd\Services\TenantContextService;

/**
 * The one way a person reads and writes a resource, on every channel.
 */
final class ResourceGateway
{
    public const DEFAULT_PER_PAGE = 30;

    public const VERSION = 'version';

    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly ResourceLayoutResolver $layouts,
        private readonly ResourceListResolver $lists,
        private readonly RecordReader $reader,
        private readonly RecordWriter $writer,
        private readonly ResourceDescriber $describer,
    ) {}

    /**
     * Whether the type declares a path of a list column or a form field.
     *
     * @internal
     *
     * @param  list<string>  $declared
     */
    public static function declares(array $declared, string $path, ?Resource $resource = null): bool
    {
        if (in_array($path, $declared, true)) {
            return true;
        }

        if (str_starts_with($path, 'custom_attributes.') && in_array('custom_attributes', $declared, true)) {
            return true;
        }

        foreach ($declared as $name) {
            if (str_starts_with($name, $path . '.')) {
                return true;
            }
        }

        if ($resource === null || ! str_contains($path, '.')) {
            return false;
        }

        foreach ($resource->fields() as $field) {
            // The keys of a map are whatever the schema stored with the record says.
            if ($field->type() === 'map' && str_starts_with($path, $field->name . '.')) {
                return true;
            }
        }

        return $resource->relationColumnOf($path) !== null;
    }

    /**
     * One page of the tenant's records.
     *
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginator<int, Model>
     */
    public function list(string $type, ResourceContext $context, array $input = []): LengthAwarePaginator
    {
        return $this->within($type, $context, Operation::List, fn(ResourceCall $call): LengthAwarePaginator => $this->reader->page($call, $input));
    }

    /**
     * One page of the list in the read shape.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>|null  $columns
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function rows(string $type, ResourceContext $context, array $input = [], ?array $columns = null): LengthAwarePaginator
    {
        return $this->within($type, $context, Operation::List, fn(ResourceCall $call): LengthAwarePaginator => $this->reader->shaped($call, $input, $columns));
    }

    /**
     * One page of the list in the read shape for a channel without a screen.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>|null  $columns
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, page: int, per_page: int, last_page: int}}
     */
    public function listValues(string $type, ResourceContext $context, array $input = [], ?array $columns = null): array
    {
        $page = $this->rows($type, $context, $input, $columns);

        return [
            'data' => array_values($page->items()),
            'meta' => [
                'total' => $page->total(),
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    /**
     * Every record the input selects, without a page, read lazily.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, label?: string, type?: string}>  $columns
     */
    public function export(string $type, ResourceContext $context, array $input, array $columns): ResourceExport
    {
        return $this->within($type, $context, Operation::List, fn(ResourceCall $call): ResourceExport => $this->reader->export($call, $input, $columns));
    }

    /**
     * The values of a list's summary row, over every record the input selects.
     *
     * @internal
     *
     * @param  array<string, mixed>  $input
     * @param  Closure(Builder<Model>): array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function listSummary(string $type, ResourceContext $context, array $input, Closure $summary): array
    {
        return $this->within($type, $context, Operation::List, fn(ResourceCall $call): array => $summary($this->reader->filtered($call, $input)));
    }

    /**
     * The records the person may list, searched and filtered, without order or page.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Model>
     */
    public function query(string $type, ResourceContext $context, ?string $search = null, array $filters = [], ?string $view = null): Builder
    {
        return $this->within($type, $context, Operation::List, fn(ResourceCall $call): Builder => $this->reader->query($call, $search, $filters, $view));
    }

    /**
     * What the static API may narrow a query by: the list filters of the type and its readable columns.
     *
     * @internal
     *
     * @return array{filters: list<string>, columns: list<string>}
     */
    public function queryableFields(string $type, ResourceContext $context, ?string $view = null): array
    {
        return $this->within($type, $context, Operation::List, fn(ResourceCall $call): array => [
            'filters' => array_values(array_unique([
                ...array_map(fn(Field $field): string => $field->name, $call->resource->listFilters()),
                ...$call->list($view)->requiredScopes,
            ])),
            'columns' => array_keys($call->columnFilterTypes()),
        ]);
    }

    /**
     * @param  int|string|array<string, mixed>  $identifier
     */
    public function get(string $type, ResourceContext $context, int|string|array $identifier): Model
    {
        return $this->within($type, $context, Operation::Get, fn(ResourceCall $call): Model => $this->reader->find($call, $identifier));
    }

    /**
     * One record in the read shape.
     *
     * @param  int|string|array<string, mixed>  $identifier
     * @return array<string, mixed>
     */
    public function read(string $type, ResourceContext $context, int|string|array $identifier): array
    {
        return $this->within($type, $context, Operation::Get, fn(ResourceCall $call): array => $this->reader->shape($call, $this->reader->find($call, $identifier)));
    }

    /**
     * The read shape of a record the caller already holds.
     *
     * @return array<string, mixed>
     */
    public function values(string $type, ResourceContext $context, Model $record): array
    {
        return $this->within($type, $context, Operation::Get, fn(ResourceCall $call): array => $this->reader->shape($call, $record));
    }

    /** @internal */
    public function mayRead(string $type, ResourceContext $context): bool
    {
        return $this->call($type, $context, fn(ResourceCall $call): bool => $call->offers(Operation::Get) && $call->permits(Operation::Get));
    }

    /**
     * The read shape of a written record, or only its id where the channel or the person reads no record.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function written(string $type, ResourceContext $context, Model $record): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $this->writtenShape($call, $record));
    }

    /**
     * Records a query of the static API selected, shaped in one call: like the form where the person reads a record, else like the list.
     *
     * @internal
     *
     * @param  Collection<int, Model>  $records
     * @return list<array<string, mixed>>
     */
    public function valuesOf(string $type, ResourceContext $context, Collection $records): array
    {
        return $this->within($type, $context, Operation::List, fn(ResourceCall $call): array => $call->offers(Operation::Get) && $call->permits(Operation::Get)
            ? $this->reader->shapeAll($call, $records)
            : $this->reader->rowsOf($call, $records));
    }

    /**
     * Create the record and answer its read shape in the same call, or only its id where the person reads no record.
     *
     * @internal
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Model, 1: array<string, mixed>}
     */
    public function createAndShape(string $type, ResourceContext $context, array $data): array
    {
        return $this->within($type, $context, Operation::Create, function (ResourceCall $call) use ($data): array {
            $record = $this->writer->create($call, $data);

            return [$record, $this->writtenShape($call, $record)];
        });
    }

    /**
     * @internal
     *
     * @return array{message: string|null, lines: list<array{label: string, value: string, secret?: bool}>}|null
     */
    public function answerOf(Model $record): ?array
    {
        return app(RecordAnswer::class)->of($record);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(string $type, ResourceContext $context, array $data): Model
    {
        return $this->within($type, $context, Operation::Create, fn(ResourceCall $call): Model => $this->writer->create($call, $data));
    }

    /**
     * Change the fields that were sent; a stale `version` is refused.
     *
     * @param  int|string|array<string, mixed>  $identifier
     * @param  array<string, mixed>  $data
     */
    public function update(string $type, ResourceContext $context, int|string|array $identifier, array $data): Model
    {
        return $this->within($type, $context, Operation::Update, fn(ResourceCall $call): Model => $this->writer->update($call, $identifier, $data));
    }

    /**
     * @param  int|string|array<string, mixed>  $identifier
     * @return array{message: string|null, lines: list<array{label: string, value: string, secret?: bool}>}|null  what the resource told about it
     */
    public function delete(string $type, ResourceContext $context, int|string|array $identifier): ?array
    {
        return $this->within($type, $context, Operation::Delete, fn(ResourceCall $call) => $this->writer->delete($call, $identifier));
    }

    /**
     * Run an action or a dialog of the type.
     *
     * @param  int|string|array<string, mixed>|null  $identifier
     * @param  array<string, mixed>  $data
     */
    public function act(string $type, string $action, ResourceContext $context, int|string|array|null $identifier = null, array $data = []): Answer
    {
        return $this->settle($this->call(
            $type,
            $context,
            fn(ResourceCall $call): Answer => $this->writer->act($call, $action, $identifier, $data),
            fn(ResourceCall $call): bool => $call->reaches(),
        ), $context);
    }

    /**
     * The answer with what the channel can follow: the page of its record and the dialog the person may run next.
     *
     * @internal
     */
    public function settle(Answer $answer, ResourceContext $context): Answer
    {
        $goesOn = $answer->record !== null && $answer->subject?->is($answer->record) !== true;

        return $answer->with(
            $answer->url ?? ($goesOn ? ResourceRoutes::formUrl($answer->record) : null),
            $answer->next === null ? null : $this->followUp($answer->next, $context),
        );
    }

    /**
     * The value of a lookup of the type. It writes nothing.
     *
     * @param  int|string|array<string, mixed>|null  $identifier
     * @param  array<string, mixed>  $parameters
     */
    public function lookup(string $type, string $lookup, ResourceContext $context, int|string|array|null $identifier = null, array $parameters = []): mixed
    {
        return $this->call(
            $type,
            $context,
            fn(ResourceCall $call): mixed => $this->reader->lookup($call, $lookup, $identifier, $parameters),
            fn(ResourceCall $call): bool => $call->reaches(),
        );
    }

    /**
     * @internal
     *
     * @return list<ResourceLookup>
     */
    public function lookups(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->lookups());
    }

    /**
     * The input fields that change when the field was set to its value in `$values`. Nothing is stored.
     *
     * @param  array<string, mixed>  $values
     * @param  int|string|null  $identifier  the record being changed; null for a new one
     * @return array<string, mixed>
     */
    public function preview(string $type, ResourceContext $context, array $values, string $changedField, int|string|null $identifier = null): array
    {
        $record = $identifier === null ? null : $this->get($type, $context, $identifier);

        return $this->call(
            $type,
            $context,
            fn(ResourceCall $call): array => $this->writer->preview($call, $values, $changedField, $record),
            fn(ResourceCall $call): bool => $call->permits($record === null ? Operation::Create : Operation::Update),
        );
    }

    /**
     * The allowed values of an input field.
     *
     * @return list<array{value: int|string, label: string}>
     */
    public function options(string $type, ResourceContext $context, string $field, ?string $search = null): array
    {
        return $this->call(
            $type,
            $context,
            fn(ResourceCall $call): array => $this->describer->options($call, $field, $search, fn(string $target, array $input): LengthAwarePaginator => $this->list($target, $context, $input)),
            fn(ResourceCall $call): bool => $call->permits(Operation::Get) || $call->permits(Operation::Create),
        );
    }

    /**
     * Whether `options()` has something to offer for a field of the form.
     *
     * @internal
     */
    public function hasOptions(string $type, ResourceContext $context): bool
    {
        return $this->call($type, $context, fn(ResourceCall $call): bool => $this->describer->hasOptions($call));
    }

    /**
     * The shape of the type in the tenant, for a machine client or a screen.
     *
     * @return array<string, mixed>
     */
    public function schema(string $type, ResourceContext $context): array
    {
        return $this->call(
            $type,
            $context,
            fn(ResourceCall $call): array => $this->describer->schema($call),
            fn(ResourceCall $call): bool => $call->reaches(),
        );
    }

    /**
     * Every path of the read shape the type declares in the tenant.
     *
     * @internal
     *
     * @return list<string>
     */
    public function declaredPaths(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->declaredPaths());
    }

    /**
     * The fields a list may filter by a column filter, with their filter type.
     *
     * @internal
     *
     * @return array<string, string>
     */
    public function columnFilterTypes(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->columnFilterTypes());
    }

    /**
     * The list a call uses for its search and its row fields.
     *
     * @internal
     *
     * @throws ValidationException
     */
    public function listOf(string $type, ResourceContext $context, ?string $view = null): ResourceList
    {
        return $this->call($type, $context, fn(ResourceCall $call): ResourceList => $call->list($view));
    }

    /**
     * @internal
     *
     * @return array<string, array{title: string, search: list<string>, columns: list<string>|null}>
     */
    public function listViews(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->listViews());
    }

    /**
     * @internal
     *
     * @return list<ResourceAction>
     */
    public function actions(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->actions());
    }

    /**
     * The actions the screens name that no action of the type answers.
     *
     * @internal
     *
     * @return list<string>
     */
    public function unknownScreenActions(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->unknownScreenActions());
    }

    /**
     * The lookups the screens name that no lookup class answers.
     *
     * @internal
     *
     * @return list<string>
     */
    public function unknownScreenLookups(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->unknownScreenLookups());
    }

    /**
     * The input fields of create and update as the tenant has them, the locked ones among them.
     *
     * @internal
     *
     * @return list<Field>
     */
    public function inputFields(string $type, ResourceContext $context): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->inputFields($call->layout()));
    }

    /**
     * The input fields a client may send, without the ones the type or its form locks.
     *
     * @return list<Field>
     */
    public function writableFields(string $type, ResourceContext $context, bool $creating): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->writableFields($creating));
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function sortColumns(string $type, ResourceContext $context, ?string $view = null): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->sortColumns($view));
    }

    /**
     * @internal
     *
     * @return list<Field>
     */
    public function listFilters(string $type, ResourceContext $context, ?string $view = null): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->listFilters($view));
    }

    /**
     * @internal
     *
     * @return array<string, string> path => type
     */
    public function columnFilters(string $type, ResourceContext $context, ?string $view = null): array
    {
        return $this->call($type, $context, fn(ResourceCall $call): array => $call->columnFilters($view));
    }

    /**
     * The dialog that follows, or null when the person may not run it on this channel; `resource` is null for a dialog that stands alone.
     *
     * @return array{resource: string|null, dialog: string, id: int|string|null, arguments: array<string, mixed>}|null
     */
    private function followUp(DialogCall $next, ResourceContext $context): ?array
    {
        $dialog = app($next->dialog);

        if ($dialog->standsAlone()) {
            return app(DialogGateway::class)->follow($next, $context);
        }

        $name = $next->dialog::name();
        $type = $this->registry->keyOf($dialog->resource());

        if (! $this->registry->has($type)) {
            return null;
        }

        return $this->call($type, $context, function (ResourceCall $call) use ($name, $next): ?array {
            $offered = null;

            foreach ($call->actions() as $action) {
                $offered = $action->name === $name ? $action : $offered;
            }

            $mayRun = $offered !== null
                && $offered->opensDialog()
                && $offered->needsRecord === ($next->recordId !== null)
                && $call->permitsAction($offered);

            return $mayRun ? ['resource' => $call->type(), 'dialog' => $name, 'id' => $next->recordId, 'arguments' => $next->arguments] : null;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function writtenShape(ResourceCall $call, Model $record): array
    {
        $offered = $call->offers(Operation::Get) || ! in_array(Operation::Get, $call->resource->operations(), true);

        return $offered && $call->permits(Operation::Get) ? $this->reader->shape($call, $record) : ['id' => $record->getKey()];
    }

    /**
     * @template TReturn
     *
     * @param  Closure(ResourceCall): TReturn  $work
     * @return TReturn
     */
    private function within(string $type, ResourceContext $context, Operation $operation, Closure $work): mixed
    {
        return $this->call($type, $context, $work, fn(ResourceCall $call): bool => $call->offers($operation) && $call->permits($operation));
    }

    /**
     * @template TReturn
     *
     * @param  Closure(ResourceCall): TReturn  $work
     * @param  (Closure(ResourceCall): bool)|null  $may
     * @return TReturn
     */
    private function call(string $type, ResourceContext $context, Closure $work, ?Closure $may = null): mixed
    {
        $call = new ResourceCall($this->registry->get($type), $context, $this->registry, $this->layouts, $this->lists);

        return TenantContextService::run($context->tenantId, function () use ($call, $work, $may): mixed {
            if ($may !== null && ! $may($call)) {
                throw new AuthorizationException(__('This action is unauthorized.'));
            }

            return app(StepRunner::class)->within($call->context, fn(): mixed => $work($call));
        });
    }
}
