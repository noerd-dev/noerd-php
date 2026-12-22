<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Composer\InstalledVersions;
use Illuminate\Console\Command;

final class NoerdInfoCommand extends Command
{
    protected $signature = 'noerd:info';

    protected $description = 'Display the current Noerd version';

    public function handle(): int
    {
        $version = InstalledVersions::isInstalled('noerd/framework') ? InstalledVersions::getPrettyVersion('noerd/framework') : null;

        $this->info('Noerd ' . ($version ?? 'unknown'));

        return self::SUCCESS;
    }
}
