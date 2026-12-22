<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Noerd\Enums\NoerdExceptionType;
use Noerd\Exceptions\NoerdException;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('answers an API client with JSON', function (): void {
    $request = Request::create('/api/zz', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);

    $response = (new NoerdException(NoerdExceptionType::AppNotAssigned, appName: 'CMS'))->render($request);

    expect($response->getStatusCode())->toBe(403)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'message' => "App 'CMS' is not assigned to this tenant",
            'type' => 'app_not_assigned',
        ]);
});

it('answers a browser with a page that needs no asset', function (NoerdExceptionType $type, string $text): void {
    $response = (new NoerdException($type, appName: 'CMS'))->render();
    $html = (string) $response->getContent();

    expect($response->getStatusCode())->toBe(403)
        ->and($html)->toContain($text)
        ->and($html)->toContain('<style>')
        ->and($html)->not->toContain('<link')
        ->and($html)->not->toContain('<script');
})->with([
    'access denied' => [NoerdExceptionType::AppAccessDenied, 'No access'],
    'not assigned' => [NoerdExceptionType::AppNotAssigned, 'is not assigned to this tenant'],
]);

it('keeps a refusal the person is answered with out of the log', function (Throwable $refusal): void {
    expect(app(ExceptionHandler::class)->shouldReport($refusal))->toBeFalse();
})->with([
    'an app' => fn(): Throwable => new NoerdException(NoerdExceptionType::AppAccessDenied, appName: 'HR'),
    'a record' => fn(): Throwable => new ResourceRefusedException('The file is in use.'),
    'a conflict' => fn(): Throwable => ResourceRefusedException::conflict(),
]);
