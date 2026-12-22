<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\ResourceContext;

/**
 * The quick menu of the installation (`app-configs/quick-menu.yml`).
 *
 * @internal
 */
final class QuickMenuConfig
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function buttons(): array
    {
        $path = AppConfigsPath::absolute('quick-menu.yml');
        $config = file_exists($path) ? StaticConfigHelper::parseYamlFile($path) : [];

        return array_values(array_filter(is_array($config['buttons'] ?? null) ? $config['buttons'] : [], 'is_array'));
    }

    /**
     * The actions and dialogs the buttons run on records of the resource on the channel.
     *
     * @return list<string>
     */
    public static function actionsOf(string $resource, string $channel = ResourceContext::SCREEN): array
    {
        $names = [];

        foreach (self::buttons() as $button) {
            foreach (is_array($button['actions'] ?? null) ? $button['actions'] : [] as $action) {
                if (is_array($action) && ($action['resource'] ?? null) === $resource && self::opens($action, $channel) && ($name = StepName::of($action)) !== null) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private static function opens(array $action, string $channel): bool
    {
        return array_key_exists(ScreenChannels::KEY, $action)
            ? ScreenChannels::entryOpens($action, $channel)
            : $channel !== ResourceContext::AGENT;
    }
}
