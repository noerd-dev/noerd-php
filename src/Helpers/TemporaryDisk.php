<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shares the temporary files of one server with the others through `noerd.files.temporary_disk`; without it they stay local.
 *
 * @internal
 */
final class TemporaryDisk
{
    private const ROOT = 'noerd-temporary';

    public static function push(string $path): void
    {
        $disk = self::disk();

        if ($disk === null) {
            return;
        }

        $stream = fopen($path, 'r');

        try {
            $disk->put(self::key($path), $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Bring the file to this server; false when nobody keeps it any more.
     */
    public static function pull(string $path, bool $fresh = false): bool
    {
        $disk = self::disk();

        if ($disk === null) {
            return is_file($path);
        }

        if (! $disk->exists(self::key($path))) {
            File::delete($path);

            return false;
        }

        if ($fresh || ! is_file($path)) {
            $stream = $disk->readStream(self::key($path));

            if ($stream === null) {
                return false;
            }

            File::ensureDirectoryExists(dirname($path));
            $partial = $path . '.' . Str::random(8);
            file_put_contents($partial, $stream);
            File::move($partial, $path);
        }

        return true;
    }

    public static function forget(string $path): void
    {
        self::disk()?->delete(self::key($path));
    }

    /**
     * Remove what is older than the lifetime and return how many files went.
     */
    public static function prune(string $directory, int $minutes): int
    {
        $disk = self::disk();
        $expired = now()->subMinutes($minutes)->getTimestamp();
        $files = array_filter($disk?->files(self::key($directory)) ?? [], fn(string $file): bool => $disk->lastModified($file) < $expired);
        $disk?->delete(array_values($files));

        return count($files);
    }

    private static function disk(): ?Filesystem
    {
        $name = config('noerd.files.temporary_disk');

        return is_string($name) && $name !== '' ? Storage::disk($name) : null;
    }

    private static function key(string $path): string
    {
        $folder = preg_match('/^[A-Za-z0-9]{40}(\.json)?$/', basename($path)) === 1 ? basename(dirname($path)) . '/' : '';

        return self::ROOT . '/' . $folder . basename($path);
    }
}
