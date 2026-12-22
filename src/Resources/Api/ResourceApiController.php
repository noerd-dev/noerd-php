<?php

declare(strict_types=1);

namespace Noerd\Resources\Api;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Noerd\Http\Refusal;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The REST API of every resource on the `api` channel: its records, never a step.
 */
final class ResourceApiController
{
    public function __construct(
        private readonly ResourceGateway $gateway,
        private readonly ResourceRegistry $registry,
    ) {}

    public function index(Request $request, string $plural): Response
    {
        return $this->run($request, $plural, fn(string $type, ResourceContext $context): array => $this->gateway->listValues(
            $type,
            $context,
            $request->except(['columns']),
            $this->columns($request),
        ));
    }

    public function show(Request $request, string $plural, string $id): Response
    {
        return $this->run($request, $plural, fn(string $type, ResourceContext $context): array => ['data' => $this->gateway->read($type, $context, $id)]);
    }

    public function store(Request $request, string $plural): Response
    {
        return $this->run($request, $plural, function (string $type, ResourceContext $context) use ($request): JsonResponse {
            $record = $this->gateway->create($type, $context, $request->except(['_method']));

            return response()->json(['data' => $this->gateway->written($type, $context, $record), ...$this->answer($record)], 201);
        });
    }

    public function update(Request $request, string $plural, string $id): Response
    {
        return $this->run($request, $plural, function (string $type, ResourceContext $context) use ($request, $id): array {
            $record = $this->gateway->update($type, $context, $id, $request->except(['id', '_method']));

            return ['data' => $this->gateway->written($type, $context, $record), ...$this->answer($record)];
        });
    }

    public function destroy(Request $request, string $plural, string $id): Response
    {
        return $this->run($request, $plural, function (string $type, ResourceContext $context) use ($id): Response {
            $answer = $this->gateway->delete($type, $context, $id);

            return $answer === null ? response()->noContent() : response()->json(['answer' => $answer]);
        });
    }

    public function schema(Request $request, string $plural): Response
    {
        return $this->run($request, $plural, fn(string $type, ResourceContext $context): array => ['data' => $this->gateway->schema($type, $context)]);
    }

    public function options(Request $request, string $plural, string $field): Response
    {
        return $this->run($request, $plural, fn(string $type, ResourceContext $context): array => [
            'data' => $this->gateway->options($type, $context, $field, $this->text($request, 'search')),
        ]);
    }

    /**
     * The body is the form as it stands, with the `id` of a stored record; the answer only what follows from the field.
     */
    public function preview(Request $request, string $plural, string $field): Response
    {
        return $this->run($request, $plural, fn(string $type, ResourceContext $context): array => [
            'data' => (object) $this->gateway->preview($type, $context, $request->except('id'), $field, $this->text($request, 'id')),
        ]);
    }

    /**
     * @return list<string>|null
     */
    private function columns(Request $request): ?array
    {
        return array_values(array_filter(array_map(mb_trim(...), explode(',', $this->text($request, 'columns') ?? '')))) ?: null;
    }

    /**
     * @throws ValidationException
     */
    private function text(Request $request, string $name): ?string
    {
        $value = $request->input($name);

        if ($value !== null && ! is_scalar($value)) {
            throw ValidationException::withMessages([$name => __('validation.string', ['attribute' => $name])]);
        }

        return $request->filled($name) ? (string) $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(Model $record): array
    {
        $answer = $this->gateway->answerOf($record);

        return $answer === null ? [] : ['answer' => $answer];
    }

    /**
     * @param  Closure(string, ResourceContext): (Response|array<string, mixed>)  $work
     */
    private function run(Request $request, string $plural, Closure $work): Response
    {
        $resource = $this->registry->byPlural($plural);

        if ($resource === null || ! $resource->opensChannel(ResourceContext::API)) {
            return (new Refusal(404, __('Not found.')))->response();
        }

        $context = ResourceContext::api();

        try {
            $result = $work($resource->key(), $context);
        } catch (Throwable $exception) {
            return Refusal::of($exception, __('The :record does not exist.', ['record' => $resource->label()]))?->response() ?? throw $exception;
        }

        return $result instanceof Response ? $result : response()->json($result);
    }
}
