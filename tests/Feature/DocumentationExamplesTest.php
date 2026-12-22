<?php

declare(strict_types=1);

use Noerd\Services\YamlSchemaService;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class);

/**
 * The kinds of files an example may be cut out of, and the example in its place there.
 *
 * @return array{0: list<string>, 1: array<string, mixed>}
 */
function zzKindsOfExample(array $config): array
{
    if (array_is_list($config)) {
        return match (true) {
            isset($config[0]['field']) || isset($config[0]['type']) => [['detail', 'list'], ['fields' => $config]],
            isset($config[0]['entries']) || isset($config[0]['source']) => [['navigation'], ['blocks' => $config]],
            isset($config[0]['title']) => [['navigation'], ['blocks' => [['title' => 'Example', 'entries' => $config]]]],
            default => [[], $config],
        };
    }

    $has = fn(string ...$keys): bool => array_intersect($keys, array_keys($config)) !== [];

    return [match (true) {
        $has('blocks') => ['navigation'],
        $has('buttons') => ['quick-menu'],
        $has('sections') => ['dashboard'],
        $has('listTitle') => ['collection'],
        $has('columns', 'bulkActions', 'defaultSort', 'searchableColumns', 'openRecord', 'filters', 'summary', 'groupBy', 'enableBulkDelete', 'displayMode', 'reorder') => ['list'],
        $has('fields', 'tabs', 'relations', 'quickCreate', 'positions') => ['detail', 'dialog', 'settings'],
        $has('actions', 'lookups') => ['list', 'detail'],
        default => [],
    }, $config];
}

it('shows only YAML the schema knows', function (string $file): void {
    $root = dirname(__DIR__, 2);
    $problems = [];

    preg_match_all('/^([ ]*)```ya?ml\n(.*?)^\1```/ms', (string) file_get_contents("{$root}/{$file}"), $blocks, PREG_SET_ORDER);

    foreach ($blocks as [, , $yaml]) {
        preg_match_all('/^[ ]*(?=\S)/m', $yaml, $margins);
        $yaml = preg_replace('/^' . min($margins[0] ?: ['']) . '/m', '', $yaml);

        try {
            $config = Yaml::parse((string) $yaml);
        } catch (ParseException $exception) {
            $problems[] = $exception->getMessage() . "\n" . $yaml;

            continue;
        }

        [$kinds, $config] = is_array($config) ? zzKindsOfExample($config) : [[], []];
        $found = array_map(fn(string $kind): array => app(YamlSchemaService::class)->validate($kind, $config), $kinds);

        if ($found !== [] && ! in_array([], $found, true)) {
            $problems[] = $kinds[0] . ': ' . implode(' / ', array_map(fn(array $problem): string => "{$problem['location']} {$problem['message']}", $found[0])) . "\n" . mb_substr((string) $yaml, 0, 160);
        }
    }

    expect($problems)->toBe([]);
})->with(function (): array {
    $root = dirname(__DIR__, 2);
    $files = [...(glob("{$root}/docs/*.md") ?: []), ...(glob("{$root}/resources/boost/skills/*/SKILL.md") ?: []), "{$root}/README.md"];

    return array_map(fn(string $path): string => mb_substr($path, mb_strlen($root) + 1), $files);
});
