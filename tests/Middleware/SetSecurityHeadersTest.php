<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('sends the security headers with a page of a guest and of a signed-in person', function (): void {
    $guest = $this->get(route('noerd.login'));

    expect($guest->headers->get('X-Frame-Options'))->toBe('SAMEORIGIN')
        ->and($guest->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'self'")
        ->and($guest->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($guest->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');

    actingAsNoerdUserForApp('ZZHEADERS');

    expect($this->get(route('noerd.profile'))->headers->get('X-Frame-Options'))->toBe('SAMEORIGIN');
});

it('keeps a header the response sets and sends none whose value is empty', function (): void {
    config()->set('noerd.security_headers.X-Frame-Options', '');
    Route::middleware('noerd-guest')->get('zz-own-headers', fn() => response('zz')->header('Content-Security-Policy', "frame-ancestors 'none'"));

    $response = $this->get('zz-own-headers');

    expect($response->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'")
        ->and($response->headers->has('X-Frame-Options'))->toBeFalse()
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');
});
