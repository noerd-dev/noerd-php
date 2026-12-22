<?php

declare(strict_types=1);

use Noerd\Helpers\IconHelper;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('lists the Lucide icon names sorted', function (): void {
    $icons = IconHelper::names();

    $sorted = $icons;
    sort($sorted);

    expect($icons)->not->toBeEmpty()
        ->and($icons)->each->toBeString()
        ->and($icons)->toBe($sorted);
});

it('knows a Lucide name with and without prefix and a registered icon, nothing else', function (): void {
    $lucide = IconHelper::names()[0];

    expect(IconHelper::isKnown($lucide))->toBeTrue()
        ->and(IconHelper::isKnown("lucide:{$lucide}"))->toBeTrue()
        ->and(IconHelper::isKnown('zz::icons.app'))->toBeTrue()
        ->and(IconHelper::isKnown('zz-no-such-icon'))->toBeFalse()
        ->and(IconHelper::isKnown(''))->toBeFalse()
        ->and(IconHelper::isKnown(null))->toBeFalse();
});

it('gives the bare icon name of a tenant app the lucide: prefix', function (): void {
    expect(IconHelper::forApp('calculator'))->toBe('lucide:calculator')
        ->and(IconHelper::forApp('lucide:calculator'))->toBe('lucide:calculator')
        ->and(IconHelper::forApp('zz::icons.app'))->toBe('zz::icons.app');
});
