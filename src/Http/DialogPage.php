<?php

declare(strict_types=1);

namespace Noerd\Http;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Noerd\Exceptions\DialogNotFoundException;
use Noerd\Helpers\FollowUrl;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Layout\LayoutDefaults;
use Noerd\Presenters\DetailPresenter;
use Noerd\Presenters\FormPresenter;
use Noerd\Presenters\LinkResolver;
use Noerd\Resources\Answer;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Dialog;
use Noerd\Resources\DialogGateway;
use Noerd\Resources\RecordAnswer;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Resources\Step;

/**
 * The page of a dialog: its YAML is the form, its save runs the dialog through the gateway.
 *
 * @internal
 */
final class DialogPage
{
    /** The session key of an answer the page shows once. */
    public const ANSWER = RecordAnswer::SESSION;

    /** The session key of the previous dialog's answer, shown above the next form. */
    public const PREVIOUS = 'noerd.dialog-previous';

    private function __construct(
        private readonly Dialog $dialog,
        private readonly ?string $resource,
    ) {}

    /**
     * The page of a dialog without a resource, or null for a name that is none.
     */
    public static function standalone(string $name): ?self
    {
        $class = app(ResourceDirectory::class)->standaloneDialog($name);

        return $class === null ? null : new self(app($class), null);
    }

    /**
     * The page of a dialog of the resource, or null for a name that is no dialog.
     */
    public static function find(string $resource, string $name): ?self
    {
        $step = self::stepOf($resource, $name);

        return $step instanceof Dialog ? new self($step, app(ResourceRegistry::class)->keyOf($resource)) : null;
    }

    /**
     * The step class of the resource by its name, or null.
     */
    public static function stepOf(string $resource, string $name): ?Step
    {
        $registry = app(ResourceRegistry::class);
        $class = app(ResourceDirectory::class)->actionsOf($registry->get($registry->keyOf($resource))::class)[$name]['class'] ?? null;

        return is_string($class) && is_subclass_of($class, Step::class) ? app($class) : null;
    }

    /**
     * Whether the step of the resource runs on several records at once (`$bulk`).
     */
    public static function runsInBulk(string $resource, string $name): bool
    {
        $registry = app(ResourceRegistry::class);

        return (app(ResourceDirectory::class)->actionsOf($registry->get($registry->keyOf($resource))::class)[$name]['bulk'] ?? false) === true;
    }

    /**
     * @param  list<string>  $ids
     * @param  string|null  $leaveUrl  where the "Close" of an answer shown on a browser page goes
     */
    public function show(Request $request, array $ids, string $saveUrl, string $name, string $page, ?string $leaveUrl = null): Response
    {
        $answer = $request->session()->pull(self::ANSWER);
        $previous = $request->session()->pull(self::PREVIOUS);
        $layout = $this->layout();
        $arguments = Arr::except($request->query(), ['ids']);
        $needsRecord = false;
        $records = [];
        $record = null;

        if ($this->resource === null) {
            $opened = $this->standaloneCall(fn(DialogGateway $dialogGateway): array => $dialogGateway->open($this->dialog::name(), $this->context(), $arguments));
            $unavailable = $opened['unavailable'];
            $values = [...LayoutDefaults::resolve($layout['fields']), ...$opened['values']];
        } else {
            $definition = $this->offered();
            $needsRecord = $definition->needsRecord;
            $records = $this->records($request, $definition, $ids);
            $record = count($records) === 1 ? $records[0] : null;

            if ($needsRecord && count($records) > 1) {
                $layout['fields'][] = ['type' => 'notice', 'span' => 12, 'label' => __('Selected: :titles', [
                    'titles' => implode(', ', array_map(fn(Model $model): string => $this->resourceClass()->title($model), $records)),
                ])];
            }

            $unavailable = $this->dialog->actingAs(NoerdAuth::user())->unavailable($record);
            $values = [
                ...($record === null ? [] : app(ResourceGateway::class)->values($this->resource, $this->context(), $record)),
                ...LayoutDefaults::resolve($layout['fields']),
                ...$this->dialog->actingAs(NoerdAuth::user())->withArguments($arguments)->defaults($record),
            ];
        }

        if ($unavailable !== null) {
            array_unshift($layout['fields'], ['type' => 'notice', 'tone' => 'warning', 'span' => 12, 'label' => $unavailable]);
        }

        return Inertia::render($page, [
            'answer' => is_array($answer) ? $answer : null,
            'leave' => $leaveUrl,
            'previous' => is_array($previous) && ($previous['dialog'] ?? null) === $this->dialog::name() ? $previous['presented'] : null,
            'detail' => fn(): array => app(FormPresenter::class)->present(
                $name,
                $layout,
                $values,
                $saveUrl,
                canSave: $unavailable === null && (! $needsRecord || $records !== []),
                modelId: $record?->getKey(),
                saveConfirm: $this->dialog->confirmation(),
            ),
        ]);
    }

    /**
     * @param  list<string>  $ids
     * @param  bool  $strict  a single record the person cannot read is a 404, else it is left out
     * @param  string|null  $leaveUrl  where a dialog opened as a browser page goes once it is done and its answer names no address
     */
    public function store(Request $request, array $ids, string $pageUrl, bool $strict, ?string $leaveUrl = null): JsonResponse|RedirectResponse
    {
        $data = $this->input($request);

        if ($this->resource === null) {
            $answers = [$this->standaloneCall(fn(DialogGateway $dialogGateway): Answer => $dialogGateway->act($this->dialog::name(), $this->context(), $data))];
        } else {
            $definition = $this->offered();

            if ($definition->needsRecord && $ids === []) {
                throw ValidationException::withMessages(['id' => __('Choose the record first.')]);
            }

            $context = $this->context();
            $answers = [];

            $act = fn(?string $id): Answer => app(ResourceGateway::class)->act($this->resource, $definition->name, $context, $id, $data);

            if (! $definition->needsRecord) {
                $answers = [$act(null)];
            } elseif (count($ids) === 1) {
                try {
                    $answers = [$act($ids[0])];
                } catch (ModelNotFoundException $exception) {
                    if ($strict) {
                        throw $exception;
                    }
                }
            } else {
                // A row that is gone or of another tenant is no refusal of this dialog.
                $answers = array_values(array_filter(RecordBatch::run($ids, function (string $id) use ($act, $strict): ?Answer {
                    try {
                        return $act($id);
                    } catch (ModelNotFoundException $exception) {
                        if ($strict) {
                            throw $exception;
                        }

                        return null;
                    }
                }, rethrowWhenNoneDone: true)));
            }
        }

        $single = count($answers) === 1 ? $answers[0] : null;
        $nextUrl = $single?->then === null ? null : $this->thenUrl($single->then);

        if ($single !== null && $nextUrl !== null) {
            $presented = $single->presented() ?? ['message' => $single->text(), 'lines' => []];
            $request->session()->flash(self::PREVIOUS, ['dialog' => $single->then['dialog'], 'presented' => $presented]);

            return $this->goOn($request, $nextUrl);
        }

        if (($presented = $single?->presented()) !== null) {
            $request->session()->flash(self::ANSWER, $presented);

            return $this->goOn($request, $pageUrl);
        }

        $message = Answer::textOf($answers) ?? __('Done.');
        // A modal closes on its own; a dialog opened as a browser page leaves it, or it would stay on the filled form.
        $url = FollowUrl::of($answers) ?? (FrameAnswer::expected($request) ? null : $leaveUrl);
        $downloads = Answer::downloadsOf($answers);

        return FrameAnswer::make($message, $url, close: true, downloads: $downloads)->respond($request);
    }

    public function resourceClass(): Resource
    {
        return app(ResourceRegistry::class)->get($this->resource ?? throw new LogicException('A dialog without a resource has no resource class.'));
    }

    private function goOn(Request $request, string $url): JsonResponse|RedirectResponse
    {
        return FrameAnswer::make(redirect: $url)->respond($request);
    }

    /**
     * The address of the dialog that follows, or null when its resource has no such route.
     *
     * @param  array<string, mixed>  $then
     */
    private function thenUrl(array $then): ?string
    {
        $resource = is_string($then['resource'] ?? null) ? $then['resource'] : null;
        $name = is_string($then['dialog'] ?? null) ? $then['dialog'] : null;
        $arguments = is_array($then['arguments'] ?? null) ? $then['arguments'] : [];

        if ($name === null) {
            return null;
        }

        if ($resource === null) {
            $class = app(ResourceDirectory::class)->standaloneDialog($name);
            $route = $class === null ? null : DialogRoutes::nameOf($class);

            return $route === null ? null : LinkResolver::url($route, $arguments);
        }

        $base = ResourceRoutes::baseOf($resource);

        if ($base === null) {
            return null;
        }

        $arguments = [...$arguments, 'dialog' => $name];
        $id = $then['id'] ?? null;

        return is_scalar($id)
            ? LinkResolver::url("{$base}.dialog", [...$arguments, 'modelId' => $id])
            : LinkResolver::url("{$base}.type-dialog", $arguments);
    }

    /**
     * The dialog as offered to the person: 404 when no screen names it, 403 without its permissions.
     */
    private function offered(): ResourceAction
    {
        $context = $this->context();

        foreach (app(ResourceGateway::class)->actions($this->resource, $context) as $action) {
            if ($action->name === $this->dialog::name()) {
                abort_unless($this->resourceClass()->permitsAction($action, $context), 403);

                return $action;
            }
        }

        abort(404);
    }

    /**
     * The records the person may read; one named record they cannot read is a 404.
     *
     * @param  list<string>  $ids
     * @return list<Model>
     */
    private function records(Request $request, ResourceAction $definition, array $ids): array
    {
        if (! $definition->needsRecord) {
            return [];
        }

        $records = [];

        foreach ($ids as $id) {
            try {
                $records[] = app(ResourceGateway::class)->get($this->resource, $this->context(), $id);
            } catch (ModelNotFoundException $exception) {
                if (count($ids) === 1) {
                    throw $exception;
                }
            }
        }

        return $records;
    }

    /**
     * Only the fields the dialog YAML writes.
     *
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        $sent = is_array($request->input('record')) ? $request->input('record') : [];
        $input = [];

        foreach (app(DetailPresenter::class)->writableFields($this->layout()['fields']) as $name) {
            if (Arr::has($sent, $name)) {
                Arr::set($input, $name, Arr::get($sent, $name));
            }
        }

        return $input;
    }

    /**
     * @return array{fields: array<int, mixed>}&array<string, mixed>
     */
    private function layout(): array
    {
        $layout = StaticConfigHelper::getDialogFields($this->dialog->yaml());
        $layout['fields'] = is_array($layout['fields'] ?? null) ? $layout['fields'] : [];

        return $layout;
    }

    private function context(): ResourceContext
    {
        return ResourceContext::screen();
    }

    /**
     * @template TReturn
     *
     * @param  Closure(DialogGateway): TReturn  $call
     * @return TReturn
     */
    private function standaloneCall(Closure $call): mixed
    {
        try {
            return $call(app(DialogGateway::class));
        } catch (DialogNotFoundException) {
            abort(404);
        } catch (AuthorizationException) {
            abort(403);
        }
    }
}
