<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Helpers\TemporaryDisk;
use Noerd\Models\NoerdLogin;
use Noerd\Services\TemporaryDownloadService;
use Noerd\Uploads\TemporaryUpload;

final class PruneCommand extends Command
{
    protected $signature = 'noerd:prune
        {--login-days=365 : How long the sign-in history is kept}';

    protected $description = 'Delete old sign-ins and temporary files';

    public function handle(TemporaryDownloadService $temporaryDownloadService): int
    {
        $logins = NoerdLogin::query()->where('created_at', '<', now()->subDays(max(1, (int) $this->option('login-days'))))->delete();
        $files = TemporaryUpload::prune() + $temporaryDownloadService->prune()
            + TemporaryDisk::prune(TemporaryUpload::directory(), TemporaryUpload::LIFETIME_MINUTES)
            + TemporaryDisk::prune($temporaryDownloadService->directory(), TemporaryDownloadService::LIFETIME_MINUTES);

        $this->components->info("Deleted {$logins} sign-ins and {$files} temporary files.");

        return self::SUCCESS;
    }
}
