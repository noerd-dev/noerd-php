<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Closure;
use Noerd\Contracts\MediaResolverContract;
use Throwable;

/**
 * The field type `mediaFile`: a file of the media library, stored as its id.
 *
 * @internal
 */
final class MediaFileField
{
    public const KINDS = ['image', 'pdf'];

    /**
     * The kind of file the field takes (`accept:`), null for any.
     *
     * @param  array<string, mixed>  $field
     */
    public static function kind(array $field): ?string
    {
        $accept = is_string($field['accept'] ?? null) ? mb_strtolower(mb_trim($field['accept'])) : null;

        return in_array($accept, self::KINDS, true) ? $accept : null;
    }

    /**
     * The only extensions the field takes (`extensions:`, lower case), empty for every one.
     *
     * @param  array<string, mixed>  $field
     * @return list<string>
     */
    public static function extensions(array $field): array
    {
        $extensions = is_array($field['extensions'] ?? null) ? $field['extensions'] : [];

        return array_values(array_unique(array_filter(
            array_map(fn(mixed $extension): string => is_string($extension) ? mb_strtolower(mb_trim($extension, " .\t\n")) : '', $extensions),
            fn(string $extension): bool => preg_match('/^[a-z0-9]{1,10}$/', $extension) === 1,
        )));
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array{available: bool, pickerUrl: string|null, file: array{id: int, name: string|null, url: string|null, preview: string|null}|null}
     */
    public static function resolve(array $field, array $record = []): array
    {
        $media = app(MediaResolverContract::class);
        $available = self::safely(fn(): bool => $media->isAvailable()) ?? false;
        $id = self::id(data_get($record, is_string($field['field'] ?? null) ? $field['field'] : ''));

        return [
            'available' => $available,
            'pickerUrl' => $available && ($field['readOnly'] ?? false) !== true ? self::pickerUrl($media, $field) : null,
            'file' => $id === null || ! $available ? null : self::file($id),
        ];
    }

    /**
     * A chosen id comes from the browser: it must name a file of the library the person sees, of the kind the field takes.
     *
     * @param  array<string, mixed>  $field
     * @return list<Closure(string, mixed, Closure): void>
     */
    public static function rules(array $field, mixed $storedValue = null): array
    {
        $kind = self::kind($field);
        $extensions = self::extensions($field);

        return [function (string $attribute, mixed $value, Closure $fail) use ($kind, $extensions, $storedValue): void {
            if ($value === null || $value === '') {
                return;
            }

            $id = self::id($value);

            if ($id === null) {
                $fail(__('The chosen file does not exist.'));

                return;
            }

            if ($id === self::id($storedValue)) {
                return;
            }

            $media = app(MediaResolverContract::class);

            if (! $media->exists($id)) {
                $fail(__('The chosen file does not exist.'));

                return;
            }

            $extension = $media->file($id)['extension'] ?? '';
            $accepted = match ($kind) {
                'image' => $media->isImage($id),
                'pdf' => $extension === 'pdf',
                default => true,
            };

            if (! $accepted) {
                $fail(__('The file must be one of the following formats: :values', ['values' => $kind === 'image' ? 'jpg, jpeg, png, gif, webp' : 'pdf']));

                return;
            }

            if ($extensions !== [] && ! in_array($extension, $extensions, true)) {
                $fail(__('The file must be one of the following formats: :values', ['values' => implode(', ', $extensions)]));
            }
        }];
    }

    public static function id(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /**
     * The picker of the library, narrowed to the extensions the field takes.
     *
     * @param  array<string, mixed>  $field
     */
    private static function pickerUrl(MediaResolverContract $media, array $field): ?string
    {
        $url = self::safely(fn(): ?string => $media->pickerUrl(self::kind($field)));
        $extensions = self::extensions($field);

        if ($url === null || $extensions === []) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['extensions' => implode(',', $extensions)]);
    }

    /**
     * @return array{id: int, name: string|null, url: string|null, preview: string|null}|null
     */
    private static function file(int $id): ?array
    {
        $media = app(MediaResolverContract::class);

        if (self::safely(fn(): bool => $media->exists($id)) !== true) {
            return null;
        }

        return [
            'id' => $id,
            'name' => self::safely(fn(): ?array => $media->file($id))['name'] ?? null,
            'url' => self::safely(fn(): ?string => $media->getRelativeUrl($id)),
            'preview' => self::safely(fn(): ?string => $media->getPreviewUrl($id)),
        ];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private static function safely(Closure $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
