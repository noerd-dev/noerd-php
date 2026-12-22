<?php

declare(strict_types=1);

use Noerd\Tests\TestCase;
use Symfony\Component\Finder\Finder;

uses(TestCase::class);

it('holds static classes only in src/Helpers', function (): void {
    assertHelpersAreStatic(dirname(__DIR__, 2) . '/src/Helpers');
});

it('names every class in src/Services a service', function (): void {
    assertServicesAreNamedService(dirname(__DIR__, 2) . '/src/Services');
});

it('has no folder Support beside Services, Helpers and Data', function (): void {
    $supportFolders = Finder::create()->directories()->in(dirname(__DIR__, 2) . '/src')->name('Support');

    expect(iterator_to_array($supportFolders))->toBeEmpty();
});
