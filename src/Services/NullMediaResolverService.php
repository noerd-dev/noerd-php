<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Support\Str;
use Noerd\Contracts\MediaResolverContract;

final class NullMediaResolverService implements MediaResolverContract
{
    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    private const MAX_BYTES = 10 * 1024 * 1024;

    public function getPreviewUrl(int $mediaId): ?string
    {
        return null;
    }

    public function exists(int $mediaId): bool
    {
        return false;
    }

    public function file(int $mediaId): ?array
    {
        return null;
    }

    public function getRelativeUrl(int $mediaId): ?string
    {
        return null;
    }

    public function getImageUrl(int $mediaId, string $variant = 'web'): ?string
    {
        return null;
    }

    /**
     * Without a library the reference is the stored URL.
     */
    public function storeUploadedFile(mixed $uploadedFile): ?string
    {
        if (! $uploadedFile) {
            return null;
        }

        // Stored on the public disk: accept only raster images with a safe extension and random name.
        $mime = $uploadedFile->getMimeType();
        if (! isset(self::ALLOWED_MIMES[$mime]) || $uploadedFile->getSize() > self::MAX_BYTES) {
            return null;
        }

        $path = $uploadedFile->storeAs('uploads', Str::uuid() . '.' . self::ALLOWED_MIMES[$mime], 'public');

        return '/storage/' . $path;
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function isImage(int $mediaId): bool
    {
        return false;
    }

    public function pickerUrl(?string $kind = 'image'): ?string
    {
        return null;
    }
}
