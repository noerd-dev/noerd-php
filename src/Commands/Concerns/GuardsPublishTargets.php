<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\ServiceProvider;

/**
 * The guard every `vendor:publish` call of an install/update command runs first.
 */
trait GuardsPublishTargets
{
    /**
     * vendor:publish resolves its targets at boot: with a moved base path it would overwrite the real installation.
     */
    protected function publishTargetsCurrentInstallation(string $tag, ?string $provider = null): bool
    {
        $paths = ServiceProvider::pathsToPublish($provider, $tag);

        if ($paths === []) {
            return false;
        }

        $base = mb_rtrim(base_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        foreach ($paths as $target) {
            if (! str_starts_with((string) $target, $base)) {
                return false;
            }
        }

        return true;
    }
}
