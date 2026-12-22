<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Testing\HelperLoader;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->packageRoot = dirname(__DIR__, 2);
});

it('defines the global test helpers, however often it is called', function (): void {
    HelperLoader::load();
    HelperLoader::load();

    expect(['validDetailPayload', 'extractRequiredLayoutFields', 'ensureTenantApp'])
        ->each(fn($helper) => $helper->toBeCallable());
});

it('keeps the helpers and the suite of the package out of the production autoload', function (): void {
    $autoload = File::json($this->packageRoot . '/composer.json')['autoload'];

    expect($autoload)->not->toHaveKey('files')
        ->and($autoload['psr-4'])->not->toHaveKey('Noerd\\Tests\\')
        ->and(array_filter($autoload['psr-4'], fn(string $folder): bool => str_starts_with($folder, 'tests')))->toBe([]);
});

it('ships the test API in the dist archive, without the suite and the contributor guide', function (): void {
    preg_match_all('#^/(\S+)\s+export-ignore$#m', File::get($this->packageRoot . '/.gitattributes'), $matches);
    $shipped = array_filter(
        ['src/Testing/HelperLoader.php', 'src/Testing/helpers.php', 'src/Testing/TestCase.php', 'src/Testing/ModuleTestCase.php', 'src/Testing/Concerns/CreatesSetupUser.php'],
        fn(string $file): bool => ! array_any($matches[1], fn(string $ignored): bool => $file === $ignored || str_starts_with($file, "{$ignored}/")),
    );

    expect($matches[1])->toContain('tests', 'AGENTS.md', 'CLAUDE.md')
        ->and($shipped)->toHaveCount(5)
        ->and(array_filter($shipped, fn(string $file): bool => ! File::exists("{$this->packageRoot}/{$file}")))->toBe([]);
});
