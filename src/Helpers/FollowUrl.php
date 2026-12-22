<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Resources\Answer;

/**
 * Where a screen goes on to after a step; only an address of this application counts.
 *
 * @internal
 */
final class FollowUrl
{
    /**
     * @param  list<Answer>  $answers
     */
    public static function of(array $answers): ?string
    {
        return count($answers) === 1 && $answers[0]->url !== null ? self::safe($answers[0]->url) : null;
    }

    public static function safe(string $url): ?string
    {
        if (RelativePath::isSafe($url)) {
            return $url;
        }

        $parts = parse_url($url);
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $requestHost = app()->bound('request') ? request()->getHost() : null;

        if (! is_array($parts) || ! isset($parts['host']) || ! in_array($parts['host'], array_filter([$host, $requestHost]), true)) {
            return null;
        }

        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return RelativePath::isSafe($path) ? $path : null;
    }
}
