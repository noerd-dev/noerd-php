<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Noerd\Providers\NoerdServiceProvider;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('runs the migrations from the package, not from published copies', function (): void {
    expect(ServiceProvider::pathsToPublish(NoerdServiceProvider::class, 'noerd-migrations'))->toBe([])
        ->and(array_map(realpath(...), app('migrator')->paths()))->toContain(realpath(dirname(__DIR__, 2) . '/database/migrations'));
});
