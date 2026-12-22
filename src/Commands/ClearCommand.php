<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Helpers\YamlCache;
use Noerd\Resources\Definition\ResourceDirectory;

final class ClearCommand extends Command
{
    protected $signature = 'noerd:clear';

    protected $description = 'Remove the cached resources and app configs';

    public function handle(ResourceDirectory $directory): int
    {
        $directory->clearCache();
        YamlCache::clear();

        $this->components->info('The noerd cache was removed.');

        return self::SUCCESS;
    }
}
