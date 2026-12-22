<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Illuminate\Support\Facades\File;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\ModulesPath;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Where the project's copy of a YAML says something else than the module that ships it.
 *
 * @internal
 */
final class ConfigCopyLinter
{
    /** Who may use a screen and where it exists: a module that closes one is not heard by an older copy. */
    private const GUARDS = ['apps', 'access', 'channels'];

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        $issues = [];

        foreach ($this->pairs() as $copy => $source) {
            [$own, $shipped] = [$this->parse($copy), $this->parse($source)];

            foreach ($own === null || $shipped === null ? [] : self::GUARDS as $key) {
                $here = $this->values($own[$key] ?? null);
                $there = $this->values($shipped[$key] ?? null);

                if ($here !== $there) {
                    $issues[] = [
                        'file' => $copy,
                        'location' => $key,
                        'severity' => ConfigLinter::WARNING,
                        'message' => sprintf('The project says [%s], the module [%s]: the project\'s copy counts.', implode(', ', $here) ?: 'nothing', implode(', ', $there) ?: 'nothing'),
                    ];
                }
            }
        }

        return $issues;
    }

    /**
     * The copies that differ from their module in anything, as paths relative to the project.
     *
     * @return list<string>
     */
    public function changed(): array
    {
        $changed = [];

        foreach ($this->pairs() as $copy => $source) {
            if ($this->parse($copy) !== $this->parse($source)) {
                $changed[] = str_replace(base_path() . '/', '', $copy);
            }
        }

        return $changed;
    }

    /**
     * The files of an installed app the project has no copy of, as paths relative to the project.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = array_filter(array_keys($this->shipped()), fn(string $copy): bool => ! is_file($copy));

        return array_values(array_map(fn(string $copy): string => str_replace(base_path() . '/', '', $copy), $missing));
    }

    /**
     * @return array<string, string> project copy => module file
     */
    private function pairs(): array
    {
        return array_filter($this->shipped(), is_file(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Every YAML shipped for an app folder the project has; a local module wins over an installed package.
     *
     * @return array<string, string> path in the project => module file
     */
    private function shipped(): array
    {
        $shipped = [];
        $directories = [];

        foreach ([...AppConfigsPath::shipped(), ...(glob(ModulesPath::absolute('*/app-configs'), GLOB_ONLYDIR) ?: [])] as $source) {
            $directories = [...$directories, ...(glob($source . '/*', GLOB_ONLYDIR) ?: [])];
        }

        foreach ($directories as $directory) {
            foreach (is_dir(AppConfigsPath::absolute(basename($directory))) ? File::allFiles($directory) : [] as $file) {
                // The navigation belongs to the project: every installation arranges its own.
                if ($file->getExtension() === 'yml' && $file->getFilename() !== 'navigation.yml') {
                    $shipped[AppConfigsPath::absolute(basename($directory) . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname()))] = $file->getPathname();
                }
            }
        }

        ksort($shipped);

        return $shipped;
    }

    /**
     * @return array<mixed>|null
     */
    private function parse(string $path): ?array
    {
        try {
            $config = Yaml::parseFile($path);
        } catch (ParseException) {
            return null;
        }

        return is_array($config) ? $config : [];
    }

    /**
     * @return list<string>
     */
    private function values(mixed $value): array
    {
        $values = array_map(fn(mixed $entry): string => is_scalar($entry) ? (string) $entry : '', is_array($value) ? array_values($value) : ($value === null ? [] : [$value]));
        sort($values);

        return $values;
    }
}
