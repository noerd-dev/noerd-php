<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('prints the version Composer installed, unknown without one', function (): void {
    $version = InstalledVersions::isInstalled('noerd/framework') ? InstalledVersions::getPrettyVersion('noerd/framework') : 'unknown';

    $this->artisan('noerd:info')
        ->expectsOutput("Noerd {$version}")
        ->assertSuccessful();
});
