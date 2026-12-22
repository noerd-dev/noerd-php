<?php

declare(strict_types=1);

namespace Noerd\Repositories;

use Illuminate\Support\Collection;
use Noerd\Contracts\SetupCollectionDefinitionRepositoryContract;
use Noerd\Data\SetupCollectionDefinitionData;
use Noerd\Helpers\StaticConfigHelper;
use Symfony\Component\Yaml\Exception\ParseException;

final class YamlSetupCollectionDefinitionRepository implements SetupCollectionDefinitionRepositoryContract
{
    public function __construct(private readonly string $basePath) {}

    public function all(?int $tenantId = null): Collection
    {
        if (! is_dir($this->basePath)) {
            return collect();
        }

        $files = glob($this->basePath . '/*.yml') ?: [];

        return collect($files)
            ->map(fn(string $path) => $this->loadFile($path))
            ->filter()
            ->sortBy(fn(SetupCollectionDefinitionData $d) => mb_strtolower($d->listTitle))
            ->values();
    }

    public function find(string $filename, ?int $tenantId = null): ?SetupCollectionDefinitionData
    {
        $path = $this->pathFor($filename);

        return file_exists($path) ? $this->loadFile($path) : null;
    }

    public function exists(string $filename, ?int $tenantId = null): bool
    {
        return file_exists($this->pathFor($filename));
    }

    public function resolveFields(string $filename): ?array
    {
        $path = $this->pathFor($filename);
        if (! file_exists($path)) {
            return null;
        }

        try {
            $fields = StaticConfigHelper::parseYamlFile($path);
        } catch (ParseException $exception) {
            report($exception);

            return null;
        }

        $fields['fields'] = array_values($fields['fields'] ?? []);

        return $fields;
    }

    private function pathFor(string $filename): string
    {
        // The filename comes from the client: only a bare identifier, or it reads any .yml on the filesystem.
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $filename)) {
            return $this->basePath . '/__invalid__.yml';
        }

        return $this->basePath . '/' . $filename . '.yml';
    }

    private function loadFile(string $path): ?SetupCollectionDefinitionData
    {
        try {
            $content = StaticConfigHelper::parseYamlFile($path);
        } catch (ParseException $exception) {
            report($exception);

            return null;
        }

        if ($content === []) {
            return null;
        }

        return SetupCollectionDefinitionData::fromArray($content, pathinfo($path, PATHINFO_FILENAME));
    }
}
