<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdUser;
use Noerd\Shell\HeaderToolContext;
use Noerd\Shell\ShellRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(NoerdUser::factory()->adminUser()->create());
    $this->asked = [];

    $shellRegistry = app(ShellRegistry::class);
    $shellRegistry->headerTool('zz.layout', function (HeaderToolContext $context): ?array {
        $this->asked[] = $context;

        return ['label' => 'Edit layout', 'icon' => 'columns-3', 'url' => "/zz/layouts/{$context->view}/{$context->component}"];
    }, sort: 20);
    $shellRegistry->headerTool('zz.first', fn(HeaderToolContext $context): array => ['label' => 'First', 'url' => '/zz/first', 'modal' => false, 'download' => true], sort: 10);
    $shellRegistry->headerTool('zz.nothing', fn(): ?array => null);
    $shellRegistry->headerTool('zz.broken', fn(): array => throw new RuntimeException('zz'));
});

it('shows the tools in the header of a list, asked with its YAML', function (): void {
    $this->get(route('noerd.languages.index'))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('list.header.tools', [
                ['key' => 'zz.first', 'label' => 'First', 'icon' => null, 'link' => ['url' => '/zz/first', 'modal' => false, 'newTab' => false], 'download' => true],
                ['key' => 'zz.layout', 'label' => 'Edit layout', 'icon' => 'columns-3', 'link' => ['url' => '/zz/layouts/list/' . $this->asked[0]->component, 'modal' => true, 'newTab' => false], 'download' => false],
            ]));

    expect($this->asked[0]->view)->toBe(HeaderToolContext::LIST)
        ->and($this->asked[0]->resource)->toBe('noerd_language')
        ->and($this->asked[0]->component)->toBeString()->not->toBeEmpty()
        ->and($this->asked[0]->modelClass)->toBe(NoerdLanguage::class);
});

it('hands a tool that draws itself to the client with its props', function (): void {
    app(ShellRegistry::class)->headerTool('zz.drawn', fn(HeaderToolContext $context): array => ['props' => ['address' => $context->url]], sort: 5);

    $this->get(route('noerd.languages.index', ['search' => 'a']))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('list.header.tools.0', ['key' => 'zz.drawn', 'props' => ['address' => route('noerd.languages.index', absolute: false)]]));
});

it('hands a tool what selects the records of the list, without its page', function (): void {
    $this->get(route('noerd.languages.index', ['search' => 'a', 'sort' => 'code', 'page' => 2, 'per_page' => 10]))->assertOk();

    expect($this->asked[0]->query)->toBe(['search' => 'a', 'sort' => 'code']);
});

it('shows the tools in the header of a form, asked with its record', function (): void {
    $language = NoerdLanguage::query()->firstOrFail();

    $this->get(route('noerd.languages.edit', ['modelId' => $language->id]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->count('detail.page.tools', 2)
            ->where('detail.page.tools.1.key', 'zz.layout')
            ->where('detail.page.tools.1.link.url', '/zz/layouts/detail/' . $this->asked[0]->component));

    expect($this->asked[0]->view)->toBe(HeaderToolContext::DETAIL)
        ->and((string) $this->asked[0]->modelId)->toBe((string) $language->id);
});
