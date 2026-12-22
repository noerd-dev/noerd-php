<?php

declare(strict_types=1);

namespace Noerd\Uploads;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Noerd\Contracts\MediaResolverContract;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\SameValue;
use Noerd\Helpers\UploadLimits;
use Noerd\Layout\FieldNames;
use Noerd\Resources\Field;

/**
 * What a save does with uploaded files: images are stored as a value, files reach the write as a {@see TemporaryUpload}.
 *
 * @internal
 */
final class FieldUploads
{
    public const TYPES = ['image', 'file', 'dropzone'];

    /** No SVG: it may carry script. */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * The form data with every uploaded image stored; any other value is a media id or the one `$stored` holds.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, mixed>  $fields
     * @param  (Closure(): array<string, mixed>)|null  $stored
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function persist(array $data, array $fields, ?Closure $stored = null): array
    {
        $current = null;

        foreach (self::imageFields($fields) as $name => $field) {
            if (! Arr::has($data, $name)) {
                continue;
            }

            $value = Arr::get($data, $name);

            if (blank($value)) {
                continue;
            }

            if (TemporaryUpload::isReference($value)) {
                Arr::set($data, $name, self::storeImage(self::resolve((string) $value, $name), $field, $name));

                continue;
            }

            $current ??= $stored !== null ? $stored() : [];

            if (SameValue::of($value, $current[$name] ?? data_get($current, $name))) {
                continue;
            }

            // An address or a path would show whatever it names to everybody who opens the record.
            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                throw ValidationException::withMessages([$name => __('Please upload the image or choose one from the media library.')]);
            }

            Arr::set($data, $name, self::chosenImage((int) $value, $name));
        }

        return $data;
    }

    /**
     * The input with every sent file as a {@see TemporaryUpload}: a reference, a multipart file or `{name, content_base64}`.
     *
     * @param  array<string, mixed>  $data
     * @param  array<array-key, Field>  $fields
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function resolved(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (! $field->isFile() || blank($value = Arr::get($data, $field->name))) {
                continue;
            }

            $multiple = $field->fileSpec()['multiple'] ?? false;
            $sent = is_array($value) && array_is_list($value) ? $value : [$value];

            if (! $multiple && count($sent) > 1) {
                throw ValidationException::withMessages([$field->name => __('Only one file can be uploaded here.')]);
            }

            $uploads = array_map(fn(mixed $file): TemporaryUpload => self::received($file, $field->name), $sent);
            Arr::set($data, $field->name, $multiple ? $uploads : $uploads[0]);
        }

        return $data;
    }

    /**
     * @param  array{accept?: list<string>|string, maxSize?: int, multiple?: bool}  $spec
     * @return Closure(string, mixed, Closure): void
     */
    public static function rule(array $spec): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($spec): void {
            foreach (is_array($value) ? $value : [$value] as $upload) {
                if (! $upload instanceof TemporaryUpload) {
                    $fail(__('Please select a file.'));

                    return;
                }

                if (($reason = self::refusal($upload, $spec)) !== null) {
                    $fail($reason);

                    return;
                }
            }
        };
    }

    /**
     * Remove the temporary files of a write that succeeded.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function discard(array $data): void
    {
        array_walk_recursive($data, function (mixed $value): void {
            if ($value instanceof TemporaryUpload) {
                $value->delete();
            }
        });
    }

    private static function received(mixed $file, string $name): TemporaryUpload
    {
        if ($file instanceof TemporaryUpload) {
            return $file;
        }

        if (TemporaryUpload::isReference($file)) {
            return self::resolve($file, $name);
        }

        if (is_array($file) && is_string($file['name'] ?? null) && is_string($file['content_base64'] ?? null)) {
            $file = TemporaryUpload::decoded($file['name'], $file['content_base64'])
                ?? throw ValidationException::withMessages([$name => __('The content is not valid base64.')]);
        }

        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages([$name => __('Please select a file.')]);
        }

        if (UploadLimits::isRefused($file)) {
            throw ValidationException::withMessages([$name => __('This file type is not allowed.')]);
        }

        return TemporaryUpload::keep($file);
    }

    private static function resolve(string $reference, string $name): TemporaryUpload
    {
        return TemporaryUpload::fromReference($reference)
            ?? throw ValidationException::withMessages([$name => __('The upload has expired. Please select the file again.')]);
    }

    /**
     * A media id comes from the browser, so it must be an image of the tenant the person may see.
     *
     * @throws ValidationException
     */
    private static function chosenImage(int $mediaId, string $name): int
    {
        $media = app(MediaResolverContract::class);

        if (! $media->exists($mediaId)) {
            throw ValidationException::withMessages([$name => __('The chosen image does not exist.')]);
        }

        if (! $media->isImage($mediaId)) {
            throw ValidationException::withMessages([
                $name => __('The file must be one of the following formats: :values', ['values' => implode(', ', self::IMAGE_EXTENSIONS)]),
            ]);
        }

        return $mediaId;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function storeImage(TemporaryUpload $upload, array $field, string $name): int|string
    {
        if ($upload->stored() !== null) {
            return $upload->stored();
        }

        if (! in_array($upload->getMimeType(), self::IMAGE_MIMES, true)) {
            throw ValidationException::withMessages([
                $name => __('The file must be one of the following formats: :values', ['values' => implode(', ', self::IMAGE_EXTENSIONS)]),
            ]);
        }

        self::check($upload, $field, $name);

        $stored = app(MediaResolverContract::class)->storeUploadedFile($upload)
            ?? throw ValidationException::withMessages([$name => __('The image could not be stored.')]);

        if ($upload->exists()) {
            $upload->remember($stored);
        }

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function check(TemporaryUpload $upload, array $field, string $name): void
    {
        if (($reason = self::refusal($upload, $field)) !== null) {
            throw ValidationException::withMessages([$name => $reason]);
        }
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function refusal(TemporaryUpload $upload, array $field): ?string
    {
        $extensions = UploadField::extensions($field);

        if ($extensions !== [] && ! in_array(mb_strtolower($upload->getClientOriginalExtension()), $extensions, true)) {
            return __('The file must be one of the following formats: :values', ['values' => implode(', ', $extensions)]);
        }

        if (UploadLimits::isDisguisedScript($upload)) {
            return __('The content of the file does not match its type.');
        }

        $kilobytes = UploadField::maxKilobytes($field);

        if ($kilobytes > 0 && $upload->getSize() > $kilobytes * 1024) {
            return __('The file may not be larger than :max KB', ['max' => $kilobytes]);
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $fields
     * @return array<string, array<string, mixed>>
     */
    private static function imageFields(array $fields): array
    {
        $found = [];

        LayoutFields::walk($fields, function (array $field) use (&$found): void {
            $name = FieldNames::of($field);

            if (is_string($name) && $name !== '' && ($field['type'] ?? null) === 'image') {
                $found[$name] = $field;
            }
        });

        return $found;
    }
}
