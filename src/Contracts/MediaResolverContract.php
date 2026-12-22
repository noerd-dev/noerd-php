<?php

declare(strict_types=1);

namespace Noerd\Contracts;

interface MediaResolverContract
{
    public function getPreviewUrl(int $mediaId): ?string;

    public function exists(int $mediaId): bool;

    /**
     * The name and the lower-case extension of a file.
     *
     * @return array{name: string, extension: string}|null
     */
    public function file(int $mediaId): ?array;

    /**
     * Get a relative URL (without domain) for a media item.
     */
    public function getRelativeUrl(int $mediaId): ?string;

    /**
     * Get a relative URL of a size-limited variant for delivering an image; a file that cannot be scaled answers its original.
     */
    public function getImageUrl(int $mediaId, string $variant = 'web'): ?string;

    /**
     * Store an uploaded file and return the reference to persist: the media id, else the relative URL, null when refused.
     */
    public function storeUploadedFile(mixed $uploadedFile): int|string|null;

    /**
     * Whether the full media module is available.
     */
    public function isAvailable(): bool;

    /**
     * Whether a media item of the current tenant is an image a browser can show.
     */
    public function isImage(int $mediaId): bool;

    /**
     * The address of the library as a file picker, or null when no library exists.
     */
    public function pickerUrl(?string $kind = 'image'): ?string;
}
