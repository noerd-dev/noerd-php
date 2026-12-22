<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Helpers\YamlCache;
use Noerd\Resources\Definition\ResourceDirectory;

final class CacheCommand extends Command
{
    protected $signature = 'noerd:cache';

    protected $description = 'Cache the resources, steps and pages of the installation and its parsed app configs';

    public function handle(ResourceDirectory $directory): int
    {
        $directory->clearCache();
        $directory->cache();
        $files = YamlCache::write();

        $this->components->info(sprintf('%d resources and %d YAML files cached.', count($directory->all()), $files));

        return self::SUCCESS;
    }
}
