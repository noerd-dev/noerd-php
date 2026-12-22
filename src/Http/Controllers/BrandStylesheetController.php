<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\Response;
use Noerd\Services\BrandService;

/**
 * The brand colors as a stylesheet; its URL carries the version, so it may be cached for good.
 *
 * @internal
 */
final class BrandStylesheetController
{
    public function __invoke(BrandService $brandService): Response
    {
        return response($brandService->stylesheet(), 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
