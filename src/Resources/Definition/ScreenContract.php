<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use Illuminate\Support\Str;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\ComponentNaming;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Resources\ResourceList;

/**
 * The contract of a resource, read off its class and the YAML of its screens.
 *
 * @internal
 */
final class ScreenContract
{
    /**
     * @return array<string, mixed>|null
     */
    public static function of(string $key, Resource $resource): ?array
    {
        $listYaml = $resource->listYaml();
        $detailYaml = $resource->detailYaml();

        if ($listYaml === null && $detailYaml === null) {
            return null;
        }

        $screens = self::files($resource);
        $list = self::config($listYaml, 'list') ?? [];
        $detail = $screens['detail'] ?? [];
        $model = $resource::model();
        $about = $list['about'] ?? $detail['about'] ?? null;

        $derived = array_filter([
            'plural' => Str::plural($key),
            'label' => Str::snake(class_basename($model), ' '),
            'about' => is_string($about) ? $about : null,
            'channels' => self::channels([...$screens['lists'], ...($screens['detail'] === null ? [] : [$screens['detail']])]),
            'createOnly' => ResourceLayoutResolver::scopes($detail),
            // A view narrows by the scopes and filters of its own YAML too.
            'filterable' => array_values(array_unique(array_merge(...array_map(
                fn(array $screen): array => [...ResourceLayoutResolver::scopes($screen), ...ResourceList::filtersOf($screen)],
                [$list, ...$screens['lists']],
            )))),
        ], fn(mixed $value): bool => $value !== null && $value !== []);

        return self::withClassContract($derived, $resource::contract());
    }

    /**
     * The screens of a resource as written: its detail and its list with every view.
     *
     * @return array{detail: array<string, mixed>, lists: list<array<string, mixed>>}
     */
    public static function screensOf(Resource $resource): array
    {
        $screens = self::files($resource);

        return ['detail' => $screens['detail'] ?? [], 'lists' => array_values(array_filter($screens['lists'], fn(array $list): bool => $list !== []))];
    }

    /**
     * @return array{detail: array<string, mixed>|null, lists: list<array<string, mixed>>} null: there is no such file
     */
    private static function files(Resource $resource): array
    {
        $listYaml = $resource->listYaml();
        $list = self::config($listYaml, 'list');

        return [
            'detail' => self::config($resource->detailYaml(), 'detail'),
            'lists' => [...($list === null ? [] : [$list]), ...($listYaml === null ? [] : self::listViews($listYaml))],
        ];
    }

    /**
     * The screens' contract with the class contract: its keys win, its lists are added.
     *
     * @param  array<string, mixed>  $derived
     * @param  array<string, mixed>  $declared
     * @return array<string, mixed>
     */
    private static function withClassContract(array $derived, array $declared): array
    {
        // Where a resource exists is said by its YAMLs, never by the class.
        unset($declared['channels']);

        // A filter the class declares is no column of the table.
        if (isset($derived['filterable'])) {
            $derived['filterable'] = array_values(array_diff($derived['filterable'], array_keys((array) ($declared['filters'] ?? []))));
        }

        foreach (ResourceDefinitionLoader::TABLE_FIELD_LISTS as $list) {
            if (array_key_exists('fields', $declared)) {
                unset($derived[$list]);
            } elseif (isset($declared[$list])) {
                $declared[$list] = array_values(array_unique([...(array) ($derived[$list] ?? []), ...(array) $declared[$list]]));
            }
        }

        return [...$derived, ...$declared];
    }

    /**
     * @param  list<array<string, mixed>>  $screens
     * @return list<string>
     */
    private static function channels(array $screens): array
    {
        $channels = array_merge([], ...array_map(ScreenChannels::known(...), $screens));

        return array_values(array_intersect([ResourceContext::API, ResourceContext::MCP, ResourceContext::AGENT], $channels));
    }

    /**
     * The YAML of a screen: the project's copy, else the module's.
     *
     * @return array<string, mixed>|null
     */
    private static function config(?string $component, string $viewType): ?array
    {
        $app = $component === null ? null : ComponentNaming::ownerApp($component);
        $path = $app === null ? null : StaticConfigHelper::resolveConfigPath($app, $viewType, $component);

        return $path === null ? null : StaticConfigHelper::parseYamlFile($path);
    }

    /**
     * The views of a list, each the project's copy, else the module's.
     *
     * @return list<array<string, mixed>>
     */
    private static function listViews(string $component): array
    {
        $app = ComponentNaming::ownerApp($component);

        if ($app === null || preg_match('/^[A-Za-z0-9_-]+$/', $app) !== 1) {
            return [];
        }

        $pattern = ComponentNaming::bareName($component) . '--*.yml';
        $files = [];

        foreach ([AppConfigsPath::absolute("{$app}"), ...StaticConfigHelper::moduleSourcePathsForApp($app)] as $root) {
            foreach (glob($root . '/lists/' . $pattern) ?: [] as $file) {
                $files[basename($file)] ??= $file;
            }
        }

        ksort($files);

        return array_values(array_map(fn(string $file): array => StaticConfigHelper::parseYamlFile($file), $files));
    }
}
