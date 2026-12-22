<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Noerd\Exceptions\DialogNotFoundException;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Http\Refusal;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('answers every refusal with its status and one body', function (Throwable $exception, int $status, array $body): void {
    $response = Refusal::of($exception)->response();

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getData(true))->toBe($body);
})->with([
    'invalid values' => [
        fn() => ValidationException::withMessages(['title' => ['Too short.', 'Not unique.'], 'rows.0.amount' => ['No number.']]),
        422,
        ['message' => 'Too short. (and 2 more errors)', 'conflict' => false, 'errors' => ['title' => ['Too short.', 'Not unique.'], 'rows.0.amount' => ['No number.']]],
    ],
    'a reason of the domain' => [fn() => new ResourceRefusedException('The month is closed.'), 422, ['message' => 'The month is closed.', 'conflict' => false]],
    'a stale version' => [fn() => ResourceRefusedException::conflict(), 409, ['message' => 'The record was changed in the meantime. Load it again and repeat your change.', 'conflict' => true]],
    'a missing permission' => [fn() => new AuthorizationException(), 403, ['message' => 'This action is unauthorized.', 'conflict' => false]],
    'a missing permission with its reason' => [fn() => new AuthorizationException('Only the owner may do that.'), 403, ['message' => 'Only the owner may do that.', 'conflict' => false]],
    'a missing record' => [fn() => new ModelNotFoundException(), 404, ['message' => 'The record does not exist.', 'conflict' => false]],
    'a step the screens do not offer' => [fn() => new StepNotOfferedException('No action [zz].'), 404, ['message' => 'No action [zz].', 'conflict' => false]],
    'a missing dialog, without its name' => [fn() => new DialogNotFoundException('zz_dialog'), 404, ['message' => 'Not found.', 'conflict' => false]],
]);

it('names a missing record in the words of the channel', function (): void {
    expect(Refusal::of(new ModelNotFoundException(), 'The invoice does not exist.')->message)->toBe('The invoice does not exist.');
});

it('leaves an unexpected exception to the error handler', function (): void {
    expect(Refusal::of(new RuntimeException('Broken.')))->toBeNull();
});

it('tells a text client the errors of each field, else the message', function (): void {
    expect(Refusal::of(ValidationException::withMessages(['title' => ['Too short.', 'Not unique.'], 'amount' => ['No number.']]))->text())
        ->toBe('title: Too short. Not unique. amount: No number.')
        ->and(Refusal::of(new ResourceRefusedException('The month is closed.'))->text())->toBe('The month is closed.');
});
