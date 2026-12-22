<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Noerd\Data\CountSource;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Presenters\LinkResolver;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Throwable;

/**
 * The number of a YAML `count:`; a refused or failing read is reported and answers null.
 *
 * @internal
 */
class CountResolverService
{
    public function __construct(
        private readonly ResourceGateway $gateway,
        private readonly ResourceDirectory $directory,
    ) {}

    /**
     * The number of a `count:` outside a record (a navigation entry, a dashboard card); its filters may read `$userId` and `$today`.
     */
    public function ofShell(mixed $config): mixed
    {
        $source = CountSource::of($config);

        if ($source === null || TenantHelper::currentTenantId() === null) {
            return null;
        }

        return $this->resolve($source, null, ResourceContext::screen()->nested(), ['userId' => NoerdAuth::id(), 'today' => now()->toDateString()]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function resolve(CountSource $source, ?string $type, ResourceContext $context, array $values = []): mixed
    {
        try {
            if ($source->lookup !== null) {
                $owner = $this->directory->keyOfLookup($source->lookup) ?? throw new InvalidArgumentException("There is no lookup [{$source->lookup}].");
                $modelId = $type === null || $type === $owner ? ($values['modelId'] ?? null) : null;
                $type = $owner;

                return $this->gateway->lookup($type, $source->lookup, $context, is_scalar($modelId) ? $modelId : null, LinkResolver::arguments($source->arguments, $values));
            }

            return $this->gateway->query((string) $source->resource, $context, filters: LinkResolver::arguments($source->filters, $values))->count();
        } catch (Throwable $exception) {
            if (! $exception instanceof AuthorizationException) {
                report($exception);
            }

            return null;
        }
    }
}
