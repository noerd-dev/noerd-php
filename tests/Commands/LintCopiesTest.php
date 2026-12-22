<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Noerd\Helpers\ModulesPath;
use Noerd\Lint\ConfigCopyLinter;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->module = ModulesPath::absolute('zz-copies/app-configs/zz-copies/lists');
    $this->project = appConfigsPath('zz-copies/lists');
    File::ensureDirectoryExists($this->module);
    File::ensureDirectoryExists($this->project);
});

afterEach(function (): void {
    File::deleteDirectory(ModulesPath::absolute('zz-copies'));
    File::deleteDirectory(appConfigsPath('zz-copies'));
});

it('warns where a copy opens a screen the module closes and only counts every other difference', function (): void {
    File::put("{$this->module}/zz-same-list.yml", "title: Same\naccess: admin\nchannels:\n  - screen\n");
    File::put("{$this->project}/zz-same-list.yml", "#A comment is no change.\ntitle: Same\naccess: admin\nchannels:\n  - screen\n");
    File::put("{$this->module}/zz-title-list.yml", "title: Shipped\naccess: admin\nchannels:\n  - mcp\n  - screen\n");
    File::put("{$this->project}/zz-title-list.yml", "title: Project\naccess: admin\nchannels:\n  - screen\n  - mcp\n");
    File::put("{$this->module}/zz-open-list.yml", "title: Open\naccess: admin\nchannels:\n  - screen\n");
    File::put("{$this->project}/zz-open-list.yml", "title: Open\naccess: members\nchannels:\n  - screen\n  - mcp\n");

    $configCopyLinter = app(ConfigCopyLinter::class);
    $issues = array_values(array_filter($configCopyLinter->lint(), fn(array $issue): bool => str_contains($issue['file'], 'zz-copies')));

    expect(array_column($issues, 'location'))->toBe(['access', 'channels'])
        ->and(array_unique(array_column($issues, 'severity')))->toBe(['warning'])
        ->and($issues[1]['message'])->toContain('[mcp, screen]')
        ->and(array_map(basename(...), array_filter($configCopyLinter->changed(), fn(string $path): bool => str_contains($path, 'zz-copies'))))
        ->toEqualCanonicalizing(['zz-open-list.yml', 'zz-title-list.yml']);

    Artisan::call('noerd:lint', ['-v' => true]);
    expect(Artisan::output())->toContain('app-configs/zz-copies/lists/zz-title-list.yml');
});
