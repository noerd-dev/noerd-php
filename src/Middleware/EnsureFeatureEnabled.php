<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Noerd\Services\FeatureRegistryService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answer 404 while a feature is off: the route twin of `showIfFeature:` (`noerd.feature:multipleTenants`).
 *
 * @internal
 */
final class EnsureFeatureEnabled
{
    public const string ALIAS = 'noerd.feature';

    public function __construct(private readonly FeatureRegistryService $featureRegistryService) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless($this->featureRegistryService->enabled($feature), 404);

        return $next($request);
    }
}
