<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Services\BoostConfigService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->folder = storage_path('framework/testing/zz-boost-config');
    $this->path = $this->folder . '/boost.json';
    File::ensureDirectoryExists($this->folder);

    $this->boostConfigService = new BoostConfigService($this->path);
    $this->writeBoostJson = fn(array $config) => File::put($this->path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

it('adds the missing entries behind the existing ones and answers what it added', function (): void {
    ($this->writeBoostJson)(['skills' => ['zz-other'], 'agents' => ['claude_code'], 'packages' => ['zz/other']]);

    $added = $this->boostConfigService->ensure(['noerd/framework'], ['zz-other', 'noerd-testing']);

    expect($added)->toBe(['packages' => ['noerd/framework'], 'skills' => ['noerd-testing']])
        ->and(File::json($this->path))->toBe([
            'skills' => ['zz-other', 'noerd-testing'],
            'agents' => ['claude_code'],
            'packages' => ['zz/other', 'noerd/framework'],
        ]);
});

it('writes in the format of Boost: indented, slashes unescaped, a newline at the end', function (): void {
    ($this->writeBoostJson)(['guidelines' => true]);

    $this->boostConfigService->ensure(['noerd/framework'], []);

    expect(File::get($this->path))->toBe("{\n    \"guidelines\": true,\n    \"packages\": [\n        \"noerd/framework\"\n    ]\n}\n");
});

it('does not write a file that holds every entry', function (): void {
    $content = '{"packages":["noerd/framework"],"skills":["noerd-testing"]}';
    File::put($this->path, $content);

    expect($this->boostConfigService->ensure(['noerd/framework'], ['noerd-testing']))->toBe(['packages' => [], 'skills' => []])
        ->and(File::get($this->path))->toBe($content);
});

it('creates no missing file', function (): void {
    expect($this->boostConfigService->exists())->toBeFalse()
        ->and($this->boostConfigService->ensure(['noerd/framework'], []))->toBe(['packages' => [], 'skills' => []])
        ->and(File::exists($this->path))->toBeFalse();
});

it('does not overwrite a file that is no JSON object', function (): void {
    File::put($this->path, "{ not json\n");

    expect($this->boostConfigService->exists())->toBeTrue()
        ->and($this->boostConfigService->isValid())->toBeFalse()
        ->and($this->boostConfigService->ensure(['noerd/framework'], []))->toBe(['packages' => [], 'skills' => []])
        ->and(File::get($this->path))->toBe("{ not json\n");
});
