<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Files;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\UploadLimits;
use Noerd\Uploads\FieldUploads;
use Noerd\Uploads\TemporaryUpload;
use Noerd\Uploads\UploadField;

/**
 * Keeps the files of an upload field while its form is open. Each field checks them again on save.
 *
 * @internal
 */
final class UploadController
{
    public function store(Request $request): JsonResponse
    {
        abort_if(TenantHelper::currentTenantId() === null, 403);

        $image = $request->input('kind') === 'image';

        $request->validate([
            'kind' => ['nullable', Rule::in(['image', 'file'])],
            'files' => ['required', 'array', 'max:' . max(1, UploadLimits::maxFilesPerRequest())],
            'files.*' => [
                'file',
                ...(UploadField::maxKilobytes([]) > 0 ? ['max:' . UploadField::maxKilobytes([])] : []),
                ...($image ? ['image', 'mimes:' . implode(',', FieldUploads::IMAGE_EXTENSIONS)] : []),
                function (string $attribute, mixed $file, Closure $fail): void {
                    if ($file instanceof UploadedFile && UploadLimits::isRefused($file)) {
                        $fail(__('This file type is not allowed.'));
                    }
                },
            ],
        ], [
            'files.*.mimes' => __('The file must be one of the following formats: :values'),
            'files.*.max' => __('The file may not be larger than :max KB'),
        ]);

        $uploads = array_map(
            fn(UploadedFile $file): array => TemporaryUpload::keep($file)->toArray(),
            array_values((array) $request->file('files')),
        );

        return response()->json(['uploads' => $uploads], 201);
    }

    /**
     * Only the person's own upload is found.
     */
    public function destroy(string $upload): JsonResponse
    {
        $found = TemporaryUpload::find($upload);

        abort_if($found === null, 404);

        $found->delete();

        return response()->json(['deleted' => true]);
    }
}
