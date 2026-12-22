<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('translates every text into the shipped languages', function (): void {
    assertTranslationsComplete(dirname(__DIR__, 2));
});

it('ships a translation for every text of the code', function (): void {
    $package = dirname(__DIR__, 2);
    $known = json_decode((string) file_get_contents($package . '/resources/lang/de.json'), true, flags: JSON_THROW_ON_ERROR);
    $missing = [];

    foreach ([...File::allFiles($package . '/src'), ...File::allFiles($package . '/resources/views')] as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all('/\b__\(\s*(?:\'((?:\\\\.|[^\'\\\\])*)\'|"((?:\\\\.|[^"\\\\$])*)")\s*[,)]/', $file->getContents(), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $text = stripslashes($match[2] ?? $match[1]);

            // `auth.failed` is a key of Laravel's own language files.
            if (preg_match('/^[a-z]+\.[a-z_.]+$/', $text) !== 1 && ! array_key_exists($text, $known)) {
                $missing[$text] = $file->getRelativePathname();
            }
        }
    }

    expect($missing)->toBe([]);
});
