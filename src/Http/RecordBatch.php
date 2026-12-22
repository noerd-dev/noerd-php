<?php

declare(strict_types=1);

namespace Noerd\Http;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Noerd\Resources\ResourceRefusedException;
use Throwable;

/**
 * One step on several records: a refused record does not stop the rest, and the answer names what was done.
 *
 * @internal
 */
final class RecordBatch
{
    /**
     * @param  list<string>  $ids
     * @param  Closure(string): mixed  $work
     * @return list<mixed>
     *
     * @throws ResourceRefusedException with "done/all — reasons" when a record was refused
     */
    public static function run(array $ids, Closure $work, bool $rethrowWhenNoneDone = false): array
    {
        $reasons = [];
        $answers = [];
        $first = null;

        foreach ($ids as $id) {
            try {
                $answers[] = $work($id);
            } catch (ResourceRefusedException|ValidationException|ModelNotFoundException|AuthorizationException $exception) {
                $first ??= $exception;
                $reasons[self::reasonOf($exception)] = true;
            }
        }

        if ($reasons === []) {
            return $answers;
        }

        // Nothing was written: the form can show the reason at its field.
        if ($rethrowWhenNoneDone && $answers === [] && $first instanceof Throwable) {
            throw $first;
        }

        throw new ResourceRefusedException(mb_trim(count($answers) . '/' . count($ids) . ' — ' . implode(' ', array_keys($reasons))));
    }

    private static function reasonOf(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof ValidationException => implode(' ', Arr::flatten($exception->errors())),
            $exception instanceof ResourceRefusedException => $exception->getMessage(),
            default => __('This action is unauthorized.'),
        };
    }
}
