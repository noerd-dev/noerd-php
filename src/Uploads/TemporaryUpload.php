<?php

declare(strict_types=1);

namespace Noerd\Uploads;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TemporaryDisk;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\UploadLimits;

/**
 * A file uploaded before its form is saved; its reference resolves only for the uploader in their tenant.
 */
final class TemporaryUpload extends UploadedFile
{
    public const PREFIX = 'noerd-upload:';

    public const LIFETIME_MINUTES = 1440;

    private static ?string $testingDirectory = null;

    private string $uploadId;

    /** @var array<string, mixed> */
    private array $meta = [];

    public static function directory(): string
    {
        return self::$testingDirectory ?? storage_path('app/private/noerd-tmp');
    }

    /**
     * Keep the uploads of a test process apart from those of the others.
     *
     * @internal
     */
    public static function useDirectoryForTesting(string $directory): void
    {
        self::$testingDirectory = $directory;
    }

    /**
     * Keep an uploaded file for the signed-in person and the selected tenant.
     */
    public static function keep(UploadedFile $file): self
    {
        File::ensureDirectoryExists(self::directory());

        // No scheduler needed: now and then an upload sweeps what earlier ones left behind.
        if (random_int(1, 50) === 1) {
            self::prune();
        }

        $id = Str::random(40);
        $meta = [
            'name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType() ?? $file->getClientMimeType(),
            'user' => NoerdAuth::user()?->getKey(),
            'tenant' => TenantHelper::currentTenantId(),
        ];

        $file->move(self::directory(), $id);
        File::put(self::metaPath($id), (string) json_encode($meta));
        TemporaryDisk::push(self::directory() . '/' . $id);
        TemporaryDisk::push(self::metaPath($id));

        return self::fromId($id, $meta);
    }

    /**
     * Keep a file a machine client sent as base64, or null when it is none.
     */
    public static function decoded(string $name, string $contentBase64): ?self
    {
        $contents = base64_decode((string) preg_replace('/\s+/', '', $contentBase64), true);

        if ($contents === false || $contents === '') {
            return null;
        }

        File::ensureDirectoryExists(self::directory());
        $path = self::directory() . '/' . Str::random(40);
        File::put($path, $contents);
        $file = new UploadedFile($path, basename(str_replace('\\', '/', $name)), null, null, true);

        if (UploadLimits::isRefused($file)) {
            File::delete($path);

            return null;
        }

        return self::keep($file);
    }

    /**
     * Remove the uploads no form picked up in time and return how many went.
     */
    public static function prune(): int
    {
        if (! is_dir(self::directory())) {
            return 0;
        }

        $expired = time() - self::LIFETIME_MINUTES * 60;
        $removed = 0;

        foreach (File::files(self::directory()) as $file) {
            if ($file->getMTime() < $expired && File::delete($file->getPathname())) {
                $removed++;
            }
        }

        return $removed;
    }

    public static function isReference(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    /**
     * The upload a reference names, or null when it is malformed, foreign or gone.
     */
    public static function fromReference(string $reference): ?self
    {
        return self::isReference($reference) ? self::find(Str::after($reference, self::PREFIX)) : null;
    }

    public static function find(string $id): ?self
    {
        if (preg_match('/^[A-Za-z0-9]{40}$/', $id) !== 1 || ! TemporaryDisk::pull(self::metaPath($id), fresh: true) || ! TemporaryDisk::pull(self::directory() . '/' . $id)) {
            return null;
        }

        $meta = json_decode((string) @file_get_contents(self::metaPath($id)), true);
        $user = NoerdAuth::user()?->getKey();

        if (! is_array($meta) || $user === null
            || (string) ($meta['user'] ?? '') !== (string) $user
            || (string) ($meta['tenant'] ?? '') !== (string) TenantHelper::currentTenantId()) {
            return null;
        }

        return self::fromId($id, $meta);
    }

    /**
     * `store()` names a file by its content; one holding markup keeps the extension it came with, so no server shows it as a page.
     */
    public function hashName($path = null): string
    {
        if (! UploadLimits::holdsScript($this)) {
            return parent::hashName($path);
        }

        $extension = preg_replace('/[^a-z0-9]/', '', mb_strtolower($this->getClientOriginalExtension())) ?: 'bin';

        return preg_replace('#\.[^./]+$#', '', parent::hashName($path)) . '.' . $extension;
    }

    public function id(): string
    {
        return $this->uploadId;
    }

    public function reference(): string
    {
        return self::PREFIX . $this->uploadId;
    }

    public function exists(): bool
    {
        return is_file($this->getPathname());
    }

    public function delete(): bool
    {
        TemporaryDisk::forget(self::metaPath($this->uploadId));
        TemporaryDisk::forget($this->getPathname());
        @unlink(self::metaPath($this->uploadId));

        return @unlink($this->getPathname());
    }

    /**
     * What a save stored this upload as, so a form sent again after a refused save stores it once.
     */
    public function stored(): int|string|null
    {
        $stored = $this->meta['stored'] ?? null;

        return is_int($stored) || is_string($stored) ? $stored : null;
    }

    public function remember(int|string $stored): void
    {
        $this->meta['stored'] = $stored;
        File::put(self::metaPath($this->uploadId), (string) json_encode($this->meta));
        TemporaryDisk::push(self::metaPath($this->uploadId));
    }

    /**
     * @return array{reference: string, name: string, size: int, mime: string|null}
     */
    public function toArray(): array
    {
        return [
            'reference' => $this->reference(),
            'name' => $this->getClientOriginalName(),
            'size' => (int) $this->getSize(),
            'mime' => $this->getClientMimeType(),
        ];
    }

    private static function metaPath(string $id): string
    {
        return self::directory() . '/' . $id . '.json';
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function fromId(string $id, array $meta): self
    {
        $upload = new self(
            self::directory() . '/' . $id,
            is_string($meta['name'] ?? null) && $meta['name'] !== '' ? $meta['name'] : $id,
            is_string($meta['mime'] ?? null) ? $meta['mime'] : null,
            null,
            true,
        );
        $upload->uploadId = $id;
        $upload->meta = $meta;

        return $upload;
    }
}
