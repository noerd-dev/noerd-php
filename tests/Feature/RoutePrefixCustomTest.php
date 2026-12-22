<?php

declare(strict_types=1);

use Noerd\Tests\TestCase;

class ZzRoutePrefixTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('noerd.routes.prefix', 'backend');
    }
}

uses(ZzRoutePrefixTestCase::class);

it('serves every page below the configured prefix', function (): void {
    expect(route('noerd.login', absolute: false))->toBe('/backend/login')
        ->and(route('noerd.users.index', absolute: false))->toStartWith('/backend/');

    $this->get('/backend/login')->assertOk();
    $this->get('/noerd/login')->assertNotFound();
    $this->get('/login')->assertNotFound();
    $this->get('/setup')->assertNotFound();
});
