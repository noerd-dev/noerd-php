<?php

declare(strict_types=1);

use Noerd\Services\BrandService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config()->set('noerd.appearance.brand', [
        'active' => 'default',
        'presets' => [
            'default' => ['brand-bg' => '#ffffff', 'brand-primary' => '#000000'],
            'zz-sand' => ['brand-bg' => '#faf8f4', 'brand-primary' => '#112233'],
        ],
        'overrides' => [],
    ]);
    $this->brandService = app(BrandService::class);
});

describe('colors', function (): void {
    it('takes the ones of the active preset, else of the default one', function (string $active, array $colors): void {
        config()->set('noerd.appearance.brand.active', $active);

        expect($this->brandService->colors())->toBe($colors);
    })->with([
        'the active preset' => ['zz-sand', ['brand-bg' => '#faf8f4', 'brand-primary' => '#112233']],
        'an unknown preset' => ['zz-unknown', ['brand-bg' => '#ffffff', 'brand-primary' => '#000000']],
    ]);

    it('takes the overrides the preset has a color for', function (?string $override, string $color): void {
        config()->set('noerd.appearance.brand.overrides', ['brand-primary' => $override, 'brand-unknown' => '#ff0000']);

        expect($this->brandService->colors())->toBe(['brand-bg' => '#ffffff', 'brand-primary' => $color]);
    })->with([
        'a color' => ['#ff0000', '#ff0000'],
        'an empty text' => ['', '#000000'],
        'null' => [null, '#000000'],
    ]);

    it('reads a single one, null for an unknown one', function (): void {
        expect($this->brandService->color('brand-primary'))->toBe('#000000')
            ->and($this->brandService->color('brand-unknown'))->toBeNull();
    });
});

describe('stylesheet', function (): void {
    it('declares the colors as custom properties of the root', function (): void {
        config()->set('noerd.appearance.brand.overrides', ['brand-bg' => '#eeeeee']);

        expect($this->brandService->stylesheet())->toBe(":root { --color-brand-bg: #eeeeee; --color-brand-primary: #000000; }\n");
    });

    it('declares nothing without a preset', function (): void {
        config()->set('noerd.appearance.brand.presets', []);

        expect($this->brandService->cssCustomProperties())->toBe('');
    });

    it('draws the check mark in the primary text color', function (): void {
        config()->set('noerd.appearance.brand.presets.default.brand-primary-text', '#abcdef');

        expect($this->brandService->stylesheet())
            ->toContain("--noerd-checkbox-check: url(\"data:image/svg+xml,%3csvg viewBox='0 0 16 16' fill='%23abcdef'");
    });

    it('has a version that changes with the brand alone', function (): void {
        $version = $this->brandService->stylesheetVersion();

        expect($this->brandService->stylesheetVersion())->toBe($version);

        config()->set('noerd.appearance.brand.overrides', ['brand-primary' => '#ff0000']);

        expect($this->brandService->stylesheetVersion())->not->toBe($version);
    });
});
