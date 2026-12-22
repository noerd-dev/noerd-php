<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\ResourceContext;

/**
 * The `channels:` of a YAML: it exists only on the channels it names, and an entry may narrow them.
 *
 * @internal
 */
final class ScreenChannels
{
    public const KEY = 'channels';

    public const NAMES = [ResourceContext::SCREEN, ResourceContext::API, ResourceContext::MCP, ResourceContext::AGENT];

    /** The YAML lists whose entries may name `channels:` of their own, besides the row menu. */
    public const ENTRY_KEYS = ['actions', 'bulkActions', 'relations', 'lookups'];

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     *
     * @throws InvalidScreenConfigException  for a channel that does not exist
     */
    public static function of(array $config, string $file): array
    {
        if (($unknown = self::unknown($config)) !== []) {
            throw InvalidScreenConfigException::at($file, self::KEY, sprintf('are %s, not %s.', implode(', ', self::NAMES), implode(', ', $unknown)));
        }

        return self::known($config);
    }

    /**
     * Ignore unknown names, so the boot comes up and `noerd:lint` can report them.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function known(array $config): array
    {
        return array_values(array_intersect(self::NAMES, array_filter(self::named($config), 'is_string')));
    }

    public static function opens(string $file, string $channel): bool
    {
        return in_array($channel, self::of(StaticConfigHelper::parseYamlFile($file), $file), true);
    }

    /**
     * Drop the entries whose own `channels:` leave the channel out.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function narrow(array $config, string $channel): array
    {
        foreach (self::ENTRY_KEYS as $key) {
            if (is_array($config[$key] ?? null)) {
                $config[$key] = self::entriesOn($config[$key], $channel);
            }
        }

        if (is_array($config['lookups'] ?? null)) {
            $config['lookups'] = array_map(fn(mixed $entry): mixed => is_array($entry) ? ($entry['lookup'] ?? null) : $entry, $config['lookups']);
        }

        foreach (is_array($config['columns'] ?? null) ? $config['columns'] : [] as $index => $column) {
            if (is_array($column) && is_array($column['actions'] ?? null)) {
                $config['columns'][$index]['actions'] = self::entriesOn($column['actions'], $channel);
            }
        }

        return $config;
    }

    /**
     * An entry without `channels:` counts wherever its file does.
     */
    public static function entryOpens(mixed $entry, string $channel): bool
    {
        return ! is_array($entry) || ! array_key_exists(self::KEY, $entry) || in_array($channel, self::known($entry), true);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function unknown(array $config): array
    {
        return array_values(array_map(
            fn(mixed $name): string => is_scalar($name) ? '[' . var_export($name, true) . ']' : '[' . get_debug_type($name) . ']',
            array_filter(self::named($config), fn(mixed $name): bool => ! in_array($name, self::NAMES, true)),
        ));
    }

    /**
     * @param  array<int|string, mixed>  $entries
     * @return list<mixed>
     */
    private static function entriesOn(array $entries, string $channel): array
    {
        return array_values(array_filter($entries, fn(mixed $entry): bool => self::entryOpens($entry, $channel)));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<mixed>
     */
    private static function named(array $config): array
    {
        return array_values((array) ($config[self::KEY] ?? []));
    }
}
