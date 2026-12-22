<?php

declare(strict_types=1);

use Noerd\Services\BrandService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('serves the brand stylesheet to a guest, cacheable for good', function (): void {
    config()->set('noerd.appearance.brand.presets', ['default' => ['brand-bg' => '#123456']]);
    config()->set('noerd.appearance.brand.overrides', []);
    config()->set('noerd.appearance.brand.active', 'default');

    $response = $this->get(route('noerd.brand.css', ['v' => app(BrandService::class)->stylesheetVersion()]))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8');

    expect($response->headers->get('Cache-Control'))->toContain('immutable')
        ->and($response->getContent())->toBe(app(BrandService::class)->stylesheet())
        ->and($response->getContent())->toContain('--color-brand-bg: #123456;');
});
