<?php

declare(strict_types=1);

namespace Noerd\Services;

use Closure;
use Noerd\Exceptions\MissingResourceContextException;
use Noerd\Helpers\NoerdAuth;
use Noerd\Resources\ResourceContext;

/**
 * The person and tenant the static API of a resource (`CustomerResource::find()`) acts for.
 */
final class ResourceContextService
{
    /** @var list<ResourceContext> */
    private array $stack = [];

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function run(ResourceContext $context, Closure $work): mixed
    {
        $this->stack[] = $context;

        try {
            return $work();
        } finally {
            array_pop($this->stack);
        }
    }

    /**
     * The channel the outermost running call came in on, or null outside of one.
     */
    public function entryChannel(): ?string
    {
        $entry = $this->stack[0] ?? null;

        return $entry === null ? null : ($entry->origin ?? $entry->channel);
    }

    /**
     * The context of the gateway call or custom page that runs, else the signed-in person in the selected tenant.
     *
     * @throws MissingResourceContextException
     */
    public function current(string $resource = 'A resource'): ResourceContext
    {
        if ($this->stack !== []) {
            return $this->stack[array_key_last($this->stack)];
        }

        if (NoerdAuth::user() === null) {
            throw MissingResourceContextException::forCall($resource);
        }

        return ResourceContext::screen();
    }
}
