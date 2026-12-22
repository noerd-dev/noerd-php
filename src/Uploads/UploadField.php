<?php

declare(strict_types=1);

namespace Noerd\Uploads;

use Closure;
use Noerd\Contracts\MediaResolverContract;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\UploadLimits;
use Throwable;

/**
 * What an upload field tells its element besides the value.
 */
final class UploadField
{
    /**
     * The resolver of a field type ({@see \Noerd\Data\FieldTypeDefinition::element()}).
     *
     * @param  'image'|'file'  $kind  what the endpoint checks an upload as
     * @return Closure(array<string, mixed>, array<string, mixed>, int|string|null): array<string, mixed>
     */
    public static function resolver(string $kind): Closure
    {
        return function (array $field, array $record = []) use ($kind): array {
            $kilobytes = self::maxKilobytes($field);
            $extensions = $kind === 'image' ? FieldUploads::IMAGE_EXTENSIONS : self::extensions($field);

            $data = [
                'upload' => [
                    'url' => route('noerd.uploads.store', [], false),
                    'kind' => $kind,
                    'multiple' => $kind !== 'image' && self::multiple($field),
                    'accept' => $extensions === [] ? null : implode(',', array_map(fn(string $extension): string => '.' . $extension, $extensions)),
                    'extensions' => $extensions,
                    'maxFileSize' => $kilobytes * 1024,
                    'maxFileSizeLabel' => $kilobytes > 0 ? FormatHelper::fileSize($kilobytes * 1024) : null,
                    'chunk' => ['files' => UploadLimits::maxFilesPerRequest(), 'bytes' => UploadLimits::maxBytesPerRequest()],
                ],
            ];

            if ($kind === 'image') {
                $name = is_string($field['field'] ?? null) ? $field['field'] : '';
                $data['preview'] = self::preview(data_get($record, $name));
                $data['upload']['picker'] = self::picker();
            }

            return $data;
        };
    }

    /**
     * What a `file` or `dropzone` field of a form takes on every channel.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    public static function spec(array $field): array
    {
        return ['type' => 'file', 'nullable' => true, 'writeOnly' => true, ...array_filter([
            'accept' => self::extensions($field),
            'maxSize' => (int) ($field['maxSize'] ?? 0),
            'multiple' => self::multiple($field),
        ])];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<string>
     */
    public static function extensions(array $field): array
    {
        $accept = $field['accept'] ?? [];
        $accept = is_string($accept) ? explode(',', $accept) : (is_array($accept) ? $accept : []);

        return array_values(array_unique(array_filter(array_map(
            fn(mixed $extension): string => mb_strtolower(mb_ltrim(mb_trim((string) $extension), '.')),
            $accept,
        ))));
    }

    /**
     * The largest file in kilobytes, never more than the server takes; `0` means no limit.
     *
     * @param  array<string, mixed>  $field
     */
    public static function maxKilobytes(array $field): int
    {
        $limits = array_filter(
            [intdiv(UploadLimits::maxFileBytes(), 1024), (int) ($field['maxSize'] ?? 0)],
            fn(int $kilobytes): bool => $kilobytes > 0,
        );

        return $limits === [] ? 0 : min($limits);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public static function multiple(array $field): bool
    {
        return (bool) ($field['multiple'] ?? ($field['type'] ?? null) === 'dropzone');
    }

    private static function picker(): ?string
    {
        try {
            return app(MediaResolverContract::class)->pickerUrl('image');
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * A media id asks the library, a URL is shown as it is.
     */
    private static function preview(mixed $value): ?string
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            try {
                return app(MediaResolverContract::class)->getPreviewUrl((int) $value);
            } catch (Throwable $exception) {
                report($exception);

                return null;
            }
        }

        return is_string($value) && $value !== '' && ! TemporaryUpload::isReference($value) ? $value : null;
    }
}
