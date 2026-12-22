<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Files;

use Noerd\Services\TemporaryDownloadService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves a kept file to whoever holds its signed link.
 *
 * @internal
 */
final class DownloadController
{
    public function show(string $download, TemporaryDownloadService $temporaryDownloadService): BinaryFileResponse
    {
        $found = $temporaryDownloadService->find($download);
        abort_if($found === null, 404);

        return $found->response();
    }
}
