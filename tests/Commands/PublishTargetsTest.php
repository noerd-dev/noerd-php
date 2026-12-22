<?php

declare(strict_types=1);

use Noerd\Commands\Concerns\GuardsPublishTargets;
use Noerd\Tests\Support\UsesThrowawayProject;
use Noerd\Tests\TestCase;

uses(TestCase::class, UsesThrowawayProject::class);

it('publishes a tag only into the current installation', function (): void {
    $guard = new class {
        use GuardsPublishTargets {
            publishTargetsCurrentInstallation as public;
        }
    };

    expect($guard->publishTargetsCurrentInstallation('noerd-assets'))->toBeTrue()
        ->and($guard->publishTargetsCurrentInstallation('zz-unknown'))->toBeFalse();

    // The targets were resolved at boot: with another base path they lie outside.
    $this->startThrowawayProject();

    expect($guard->publishTargetsCurrentInstallation('noerd-assets'))->toBeFalse();
});
