<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Noerd\Helpers\AppConfigsPath;
use Noerd\Layout\OptionSource;
use Noerd\Models\NoerdCollection;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Field;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\ListCellRendererRegistryService;
use Noerd\Services\PicklistRegistryService;
use Throwable;

/**
 * Finds the picklists, setup collections, resources, lookups and cells a YAML names and nobody answers.
 *
 * @internal
 */
final class SourceLinter
{
    /** Keys whose maps hold names and values of the project, not of the core. */
    private const FREE_MAPS = ['arguments', 'default', 'placeholders'];

    /** How many letters a key may differ from a defined one to be its misspelling. */
    private const TYPO_DISTANCE = 2;

    /** @var list<array{location: string, message: string}> */
    private array $issues = [];

    /** @var list<string> */
    private array $collections = [];

    /** @var array<string, true> */
    private array $undefinedCollections = [];

    public function __construct(
        private readonly PicklistRegistryService $picklistRegistryService,
        private readonly ListCellRendererRegistryService $listCellRendererRegistryService,
        private readonly ResourceRegistry $registry,
        private readonly ResourceDirectory $directory,
    ) {}

    /**
     * Read the setup collections the app-configs directories and the tenants define.
     *
     * @param  list<string>  $directories
     */
    public function readCollections(array $directories): void
    {
        $files = array_merge(...array_map(
            fn(string $directory): array => glob($directory . '/setup/collections/*.yml') ?: [],
            [AppConfigsPath::absolute(), ...$directories],
        ));

        try {
            $stored = NoerdCollection::query()->acrossTenants()->distinct()->pluck('collection_key')->all();
        } catch (Throwable) {
            $stored = [];
        }

        $this->undefinedCollections = [];
        $this->collections = array_values(array_unique([
            ...array_map(fn(string $file): string => mb_strtoupper(basename($file, '.yml')), $files),
            ...$stored,
        ]));
    }

    /**
     * The setup collections a YAML names and nothing defines: a module may leave them to the installation.
     *
     * @return list<string>
     */
    public function undefinedCollections(): array
    {
        return array_keys($this->undefinedCollections);
    }

    /**
     * @param  array<int|string, mixed>  $config
     * @return list<array{location: string, message: string}>
     */
    public function lint(array $config): array
    {
        $this->issues = [];
        $this->visit($config, '', '');

        return $this->issues;
    }

    /**
     * @param  array<int|string, mixed>  $node
     * @param  string  $list  the key of the list the node is an entry of
     */
    private function visit(array $node, string $at, string $list): void
    {
        $picklist = OptionSource::picklist($node);
        $collection = OptionSource::collection($node);
        $type = $node['type'] ?? null;

        if ($picklist !== null && ! $this->picklistRegistryService->has($picklist)) {
            $this->add("{$at}.options", "The picklist `{$picklist}` is not registered — there is nothing to choose.");
        }

        if ($collection !== null) {
            $this->checkCollection($collection['key'], "{$at}.options");
        }

        if ($list === 'columns' && is_string($node['cell'] ?? null) && ! $this->listCellRendererRegistryService->has($node['cell'])) {
            $this->add("{$at}.cell", "The cell `{$node['cell']}` is not registered — the column is drawn by its type.");
        }

        if (($list === 'filters' && $type === 'resource') || $type === 'pickMany') {
            $this->checkResource($node['resource'] ?? null, "{$at}.resource");
        }

        if ($type === 'lookup') {
            $this->checkLookup($node['lookup'] ?? '', "{$at}.lookup");
        }

        if (is_array($node['count'] ?? null)) {
            $this->checkCount($node['count'], "{$at}.count");
        }

        $handedOn = is_array($node['arguments'] ?? null) ? ($node['arguments']['resource'] ?? null) : null;

        if ($handedOn !== null && ! (is_string($handedOn) && str_starts_with($handedOn, '$'))) {
            $this->checkResource($handedOn, "{$at}.arguments.resource");
        }

        foreach ($node as $key => $child) {
            if (! is_array($child) || in_array($key, self::FREE_MAPS, true) || ($key === 'filters' && ! array_is_list($child))) {
                continue;
            }

            if (is_int($key)) {
                $this->visit($child, "{$at}[" . (is_string($child['field'] ?? null) ? $child['field'] : $key) . ']', $list);
            } else {
                $this->visit($child, "{$at}.{$key}", $key);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $count
     */
    private function checkCount(array $count, string $at): void
    {
        $this->checkLookup($count['lookup'] ?? null, $at);

        if (! is_string($count['resource'] ?? null) || ! $this->checkResource($count['resource'], $at)) {
            return;
        }

        $known = array_map(fn(Field $field): string => $field->name, $this->registry->get($count['resource'])->listFilters());

        foreach (array_diff(array_keys(is_array($count['filters'] ?? null) ? $count['filters'] : []), $known) as $filter) {
            $this->add("{$at}.filters", "The resource `{$count['resource']}` cannot be filtered by `{$filter}` — it would count every row.");
        }
    }

    private function checkLookup(mixed $lookup, string $at): void
    {
        if (is_string($lookup) && $this->directory->keyOfLookup($lookup) === null) {
            $this->add($at, "There is no lookup `{$lookup}` — nothing is shown.");
        }
    }

    private function checkResource(mixed $resource, string $at): bool
    {
        if (is_string($resource) && $this->registry->has($resource)) {
            return true;
        }

        $this->add($at, sprintf('No resource [%s] exists.', is_scalar($resource) ? (string) $resource : ''));

        return false;
    }

    private function checkCollection(string $collection, string $at): void
    {
        if (in_array($collection, $this->collections, true)) {
            return;
        }

        $meant = array_find($this->collections, fn(string $known): bool => levenshtein(mb_strtoupper($collection), $known) <= self::TYPO_DISTANCE);

        if ($meant === null) {
            $this->undefinedCollections[$collection] = true;
        } else {
            $this->add($at, "There is no setup collection `{$collection}` — did you mean `{$meant}`?");
        }
    }

    private function add(string $at, string $message): void
    {
        $this->issues[] = ['location' => mb_ltrim($at, '.'), 'message' => $message];
    }
}
