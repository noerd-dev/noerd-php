<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('names no frontend in a layer every channel uses', function (string $directory): void {
    $root = dirname(__DIR__, 2);
    $violations = [];

    foreach (File::allFiles($root . '/' . $directory) as $file) {
        $code = php_strip_whitespace($file->getPathname());

        foreach (['Inertia\\', 'Illuminate\\Support\\Js'] as $forbidden) {
            if (preg_match('/(?<![\w\\\\])' . preg_quote($forbidden, '/') . '/', $code) === 1) {
                $violations[] = $file->getRelativePathname() . ' references ' . $forbidden;
            }
        }
    }

    expect($violations)->toBe([]);
})->with([
    'records' => ['src/Resources'],
    'layout' => ['src/Layout'],
    'model traits' => ['src/Traits'],
]);
