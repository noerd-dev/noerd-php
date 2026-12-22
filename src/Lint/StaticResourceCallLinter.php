<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ResourceRegistry;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Lints the static resource API out of the domain services and the resources themselves.
 *
 * @internal
 */
final class StaticResourceCallLinter
{
    private const METHODS = 'find|findOrFail|query|where|search|create|destroy|act';

    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly ResourceDirectory $directory,
    ) {}

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        $names = [];

        foreach ($this->registry->all() as $resource) {
            $names[] = preg_quote(class_basename($resource), '/');
        }

        if ($names === []) {
            return [];
        }

        $call = '/\b(' . implode('|', array_unique($names)) . ')::(' . self::METHODS . ')\(/';
        $own = '/\b(static|self)::(' . self::METHODS . ')\(/';
        $issues = [];

        foreach (['Services' => 'A domain service checks no permission: it reads and writes its models, never through the static resource API (%s).', 'Resources' => 'A resource writes through its domain service; the static resource API (%s) inside a resource would run the gateway again.'] as $folder => $message) {
            foreach ($this->directory->siblingDirectories($folder) as $directory) {
                foreach ($this->files($directory) as $file) {
                    $source = (string) file_get_contents($file);
                    $pattern = $folder === 'Resources' ? [$call, $own] : [$call];

                    foreach ($pattern as $regex) {
                        if (preg_match_all($regex, $source, $matches, PREG_OFFSET_CAPTURE) > 0) {
                            foreach ($matches[0] as [$match, $offset]) {
                                $line = mb_substr_count(mb_strcut($source, 0, $offset), "\n") + 1;
                                $issues[] = ['file' => $file, 'location' => "line {$line}", 'severity' => ConfigLinter::ERROR, 'message' => sprintf($message, mb_rtrim($match, '('))];
                            }
                        }
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
