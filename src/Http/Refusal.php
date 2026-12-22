<?php

declare(strict_types=1);

namespace Noerd\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Noerd\Exceptions\CustomPageNotFoundException;
use Noerd\Exceptions\DialogNotFoundException;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Resources\ResourceRefusedException;
use Throwable;

/**
 * Why a call was refused, in the one form every channel answers: `{message, conflict, errors?}` with its status.
 */
final readonly class Refusal
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public int $status,
        public string $message,
        public array $errors = [],
        public bool $conflict = false,
    ) {}

    /**
     * The refusal an exception stands for, or null for an exception that is no refusal.
     *
     * @param  string|null  $notFound  the text of a record that does not exist
     */
    public static function of(Throwable $exception, ?string $notFound = null): ?self
    {
        return match (true) {
            $exception instanceof ValidationException => new self(422, $exception->getMessage(), array_map(array_values(...), $exception->errors())),
            $exception instanceof ResourceRefusedException => new self($exception->status(), $exception->getMessage(), conflict: $exception->isConflict()),
            $exception instanceof AuthorizationException => new self(403, self::forbidden($exception)),
            $exception instanceof ModelNotFoundException => new self(404, $notFound ?? __('The record does not exist.')),
            $exception instanceof StepNotOfferedException => new self(404, $exception->getMessage()),
            $exception instanceof DialogNotFoundException, $exception instanceof CustomPageNotFoundException => new self(404, __('Not found.')),
            default => null,
        };
    }

    /**
     * @return array{message: string, conflict: bool, errors?: array<string, list<string>>}
     */
    public function body(): array
    {
        return [
            'message' => $this->message,
            'conflict' => $this->conflict,
            ...($this->errors === [] ? [] : ['errors' => $this->errors]),
        ];
    }

    public function response(): JsonResponse
    {
        return new JsonResponse($this->body(), $this->status);
    }

    /**
     * The refusal as one line for a client that reads text only (MCP): the field errors, else the message.
     */
    public function text(): string
    {
        if ($this->errors === []) {
            return $this->message;
        }

        return implode(' ', array_map(
            fn(string $field, array $messages): string => $field . ': ' . implode(' ', $messages),
            array_keys($this->errors),
            $this->errors,
        ));
    }

    private static function forbidden(AuthorizationException $exception): string
    {
        $message = $exception->getMessage();

        return $message === '' || $message === 'This action is unauthorized.' ? __('This action is unauthorized.') : $message;
    }
}
