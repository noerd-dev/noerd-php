<?php

declare(strict_types=1);

namespace Noerd\Http;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page shown inside another page, as a modal or embedded in a tab.
 */
final class Frame
{
    public const HEADER = 'X-Noerd-Frame';

    public const MODAL = 'modal';

    public const EMBED = 'embed';

    public static function kind(?Request $request = null): ?string
    {
        $kind = ($request ?? request())->header(self::HEADER);

        return in_array($kind, [self::MODAL, self::EMBED], true) ? $kind : null;
    }

    public static function active(?Request $request = null): bool
    {
        return self::kind($request) !== null;
    }

    /**
     * Make exceptions render as JSON for a write sent from a frame.
     */
    public static function expectData(Request $request): void
    {
        if (self::active($request) && ! $request->isMethodSafe()) {
            $request->headers->set('Accept', 'application/json');
        }
    }

    /**
     * Turn the redirect of a write into JSON for a frame, which cannot follow a redirect.
     */
    public static function answer(Request $request, Response $response): Response
    {
        if (! $response instanceof RedirectResponse || $request->isMethodSafe() || ! FrameAnswer::expected($request)) {
            return $response;
        }

        $target = $response->getTargetUrl();

        return FrameAnswer::flashed(Inertia::pullFlashed($request), $target === url()->previous() ? null : self::relative($request, $target))->response();
    }

    /**
     * The address of the own host without scheme and host; another address stays as it is.
     */
    public static function relative(Request $request, string $url): string
    {
        $root = $request->getSchemeAndHttpHost();

        return str_starts_with($url, $root . '/') || $url === $root ? (mb_substr($url, mb_strlen($root)) ?: '/') : $url;
    }
}
