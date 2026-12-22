<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class);

beforeEach(function (): void {
    $this->boostPath = dirname(__DIR__, 2) . '/resources/boost';
});

it('renders the guideline through Blade with the braces of its examples', function (): void {
    $guideline = Blade::render(File::get($this->boostPath . '/guidelines/core.blade.php'));

    expect($guideline)
        ->toContain('@noerd/react', "{__('Dashboard')}")
        ->not->toContain('verbatim');
});

it('ships every skill with the name and description Boost finds it by', function (): void {
    $skills = File::directories($this->boostPath . '/skills');

    expect($skills)->not->toBeEmpty();

    foreach ($skills as $skill) {
        preg_match('/\A---\n(.*?)\n---\n/s', File::get($skill . '/SKILL.md'), $matches);
        $frontMatter = Yaml::parse($matches[1] ?? '');

        expect($frontMatter['name'] ?? null)->toBe(basename($skill))
            ->and($frontMatter['description'] ?? null)->toBeString()->not->toBeEmpty("{$skill} has no description");
    }
});
