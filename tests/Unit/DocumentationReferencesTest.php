<?php

declare(strict_types=1);

use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * @return array<string, list<string>>
 */
function zzDocumentedCodeSpans(): array
{
    $spans = [];

    foreach (glob(dirname(__DIR__, 2) . '/docs/*.{md,html}', GLOB_BRACE) ?: [] as $path) {
        $text = (string) file_get_contents($path);

        if (str_ends_with($path, '.html')) {
            $spans[basename($path)] = [html_entity_decode(strip_tags($text))];

            continue;
        }

        preg_match_all('/`([^`\n]+)`/', $text, $matches);
        $spans[basename($path)] = $matches[1];
    }

    return $spans;
}

/**
 * @return array<string, list<class-string>>
 */
function zzCoreClassesByShortName(): array
{
    $source = dirname(__DIR__, 2) . '/src/';
    $classes = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = mb_substr($file->getPathname(), mb_strlen($source), -4);
        $classes[basename($relative)][] = 'Noerd\\' . str_replace('/', '\\', $relative);
    }

    return $classes;
}

function zzIsDeclared(string $name): bool
{
    return class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name);
}

it('names only classes of the core that exist', function (): void {
    $package = dirname(__DIR__, 2);
    $missing = [];

    foreach (zzDocumentedCodeSpans() as $page => $spans) {
        foreach ($spans as $span) {
            preg_match_all('/Noerd\\\\[A-Z]\w*(?:\\\\[A-Z]\w*)*/', str_replace('\\\\', '\\', $span), $matches);

            foreach ($matches[0] as $name) {
                $segments = explode('\\', $name);
                $folder = ($segments[1] ?? '') === 'Tests' ? '/tests' : '/src/' . ($segments[1] ?? '');

                if (! file_exists($package . $folder) && ! file_exists($package . $folder . '.php')) {
                    continue;
                }

                $path = $package . ($segments[1] === 'Tests' ? '/tests/' . implode('/', array_slice($segments, 2)) : '/src/' . implode('/', array_slice($segments, 1)));

                if (! zzIsDeclared($name) && ! is_dir($path)) {
                    $missing[] = "{$page}: {$name}";
                }
            }
        }
    }

    expect(array_values(array_unique($missing)))->toBe([]);
});

it('names only methods the classes of the core have', function (): void {
    $classes = zzCoreClassesByShortName();
    $missing = [];

    foreach (zzDocumentedCodeSpans() as $page => $spans) {
        foreach ($spans as $span) {
            preg_match_all('/\b([A-Z]\w*)::([a-zA-Z_]\w*)\(/', $span, $matches, PREG_SET_ORDER);

            foreach ($matches as [, $shortName, $method]) {
                if (! isset($classes[$shortName])) {
                    continue;
                }

                $found = array_filter($classes[$shortName], fn(string $class): bool => zzIsDeclared($class) && method_exists($class, $method));

                if ($found === []) {
                    $missing[] = "{$page}: {$shortName}::{$method}()";
                }
            }
        }
    }

    expect(array_values(array_unique($missing)))->toBe([]);
});
