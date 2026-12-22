<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Setup;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Noerd\Models\NoerdLanguage;

/**
 * The language translatable fields are edited in, for this session.
 *
 * @internal
 */
final class LanguageSwitchController
{
    public function __invoke(Request $request): JsonResponse|RedirectResponse
    {
        $code = (string) $request->input('code');

        if (in_array($code, NoerdLanguage::activeCodes(), true)) {
            session([NoerdLanguage::SESSION_KEY => $code]);
        }

        return $request->expectsJson() ? new JsonResponse(['language' => NoerdLanguage::selectedCode()]) : back();
    }
}
