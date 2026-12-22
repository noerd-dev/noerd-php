<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Presenters\DetailPresenter;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['noerd.appearance.theme' => 'compact']);

    writeScreenYaml('zztheme::zz-opinionated-detail', [
        'theme' => 'numbered',
        'fields' => [
            ['field' => 'name', 'type' => 'text', 'theme' => 'default'],
            ['type' => 'block', 'title' => 'Nested', 'theme' => 'numbered', 'fields' => [
                ['field' => 'nested', 'type' => 'text', 'theme' => 'display'],
            ]],
        ],
    ], 'detail');
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zztheme'));
});

it('draws a form in the theme of the installation, whatever its YAML names on the form, a block or a field', function (): void {
    $layout = StaticConfigHelper::getComponentFields('zztheme::zz-opinionated-detail');
    $block = app(DetailPresenter::class)->panels($layout, null, [], false)[0]['block'];
    $nested = $block['fields'][1]['block'];

    expect([$layout['theme'], $block['theme'], $block['fields'][0]['theme'], $nested['theme'], $nested['fields'][0]['theme']])
        ->toBe(array_fill(0, 5, 'compact'));
});

it('draws a record to read as text, down to the fields of a nested block', function (): void {
    $layout = [...StaticConfigHelper::getComponentFields('zztheme::zz-opinionated-detail'), 'theme' => DetailPresenter::DISPLAY_THEME];
    $nested = app(DetailPresenter::class)->panels($layout, null, [], true)[0]['block']['fields'][1]['block'];

    expect($nested['theme'])->toBe('display')
        ->and($nested['fields'][0]['theme'])->toBe('display')
        ->and($nested['fields'][0]['field']['resolved'])->toHaveKey('display');
});

it('draws a form in the default theme while the configured one cannot be chosen', function (string $theme): void {
    config(['noerd.appearance.theme' => $theme]);

    expect(StaticConfigHelper::getComponentFields('zztheme::zz-opinionated-detail')['theme'])->toBe('default');
})->with([
    'a theme nobody registered' => ['zz-nowhere'],
    'the internal theme of the settings' => ['settings'],
    'the internal theme of a record to read' => ['display'],
]);

it('hands every page what the frontend needs to draw a form', function (): void {
    config(['noerd.appearance.theme' => 'numbered']);
    actingAsNoerdUserForApp('ZZTHEME');

    $this->withoutVite()->get(route('noerd.apps'))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('app.theme.name', 'numbered')
        ->has('app.theme.gridClasses')
        ->has('app.theme.buttonClasses')
        ->has('app.currency.symbol'));
});
