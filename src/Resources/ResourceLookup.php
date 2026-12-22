<?php

declare(strict_types=1);

namespace Noerd\Resources;

/**
 * A lookup as the gateway offers it: it reads one record or the type and changes nothing.
 */
final readonly class ResourceLookup
{
    /**
     * @param  list<Field>  $parameters
     * @param  class-string<Lookup>  $class
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $parameters,
        public bool $needsRecord,
        public string $class,
    ) {}

    public function permission(): Operation
    {
        return $this->needsRecord ? Operation::Get : Operation::List;
    }
}
