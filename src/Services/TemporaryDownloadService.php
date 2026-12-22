<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Noerd\Helpers\TemporaryDisk;
use Noerd\Resources\Download;
use SplFileInfo;

/**
 * Keeps the files an answer links to; the signature of the link is its authorization.
 *
 * @internal
 */
final class TemporaryDownloadService
{
    public const LIFETIME_MINUTES = 60;

    public function directory(): string
    {
        return storage_path('app/private/noerd-downloads');
    }

    /**
     * The path of a new temporary file.
     */
    public function path(): string
    {
        File::ensureDirectoryExists($this->directory());

        // No scheduler needed: now and then a new file sweeps what nobody fetched.
        if (random_int(1, 50) === 1) {
            $this->prune();
        }

        return $this->directory() . '/' . Str::random(40);
    }

    /**
     * @return array{name: string, mime: string, size: int, url: string, expires_at: string}
     */
    public function keep(Download $download): array
    {
        $path = $download->isTemporary() && dirname($download->path) === $this->directory() ? $download->path : $this->path();

        if ($path !== $download->path) {
            $download->isTemporary() ? File::move($download->path, $path) : File::copy($download->path, $path);
        }

        $expires = now()->addMinutes(self::LIFETIME_MINUTES);
        File::put($path . '.json', (string) json_encode(['name' => $download->name, 'mime' => $download->mime, 'inline' => $download->isInline()]));
        TemporaryDisk::push($path);
        TemporaryDisk::push($path . '.json');

        return [
            'name' => $download->name,
            'mime' => $download->mime,
            'size' => (int) File::size($path),
            'url' => URL::temporarySignedRoute('noerd.downloads.show', $expires, ['download' => basename($path)]),
            'expires_at' => $expires->toAtomString(),
        ];
    }

    public function find(string $id): ?Download
    {
        $path = $this->directory() . '/' . $id;

        if (preg_match('/^[A-Za-z0-9]{40}$/', $id) !== 1 || ! TemporaryDisk::pull($path) || ! TemporaryDisk::pull($path . '.json')) {
            return null;
        }

        $meta = json_decode(File::get($path . '.json'), true);

        if (! is_array($meta) || ! is_string($meta['name'] ?? null) || ! is_string($meta['mime'] ?? null)) {
            return null;
        }

        $download = Download::file($path, $meta['name'], $meta['mime']);

        return ($meta['inline'] ?? false) === true ? $download->inline() : $download;
    }

    /**
     * Remove the files whose link has expired and return how many went.
     */
    public function prune(): int
    {
        if (! is_dir($this->directory())) {
            return 0;
        }

        $expired = now()->subMinutes(self::LIFETIME_MINUTES)->getTimestamp();

        return count(array_filter(
            File::files($this->directory()),
            fn(SplFileInfo $file): bool => $file->getMTime() < $expired && File::delete($file->getPathname()),
        ));
    }
}
