<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Facades\File;

/**
 * The folders of `app-configs/` that always exist, kept in git by a `.gitkeep`.
 *
 * @internal
 */
final class AppConfigFolders
{
    /** @var list<string> */
    public const APP_FOLDERS = ['lists', 'details', 'settings'];

    public static function ensureForApp(string $appDirectory): void
    {
        foreach (self::APP_FOLDERS as $folder) {
            self::ensure($appDirectory . DIRECTORY_SEPARATOR . $folder);
        }
    }

    private static function ensure(string $directory): void
    {
        File::ensureDirectoryExists($directory);

        if (File::files($directory, true) === [] && File::directories($directory) === []) {
            File::put($directory . DIRECTORY_SEPARATOR . '.gitkeep', '');
        }
    }
}
