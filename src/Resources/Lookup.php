<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Support\Str;
use LogicException;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\BoundMethod;
use ReflectionMethod;

/**
 * A value read from a resource: `handle()` takes the record, services and the input it names, and changes nothing.
 */
abstract class Lookup
{
    /** @var class-string<Resource> */
    protected string $resource;

    private ?NoerdUser $user = null;

    abstract public function description(): string;

    /** @internal */
    final public static function name(): string
    {
        return Str::snake(class_basename(static::class));
    }

    /** @internal */
    final public function actingAs(?NoerdUser $user): static
    {
        $this->user = $user;

        return $this;
    }

    /**
     * @internal
     *
     * @throws LogicException for a lookup without a `handle()` that answers a value
     */
    final public function handler(): BoundMethod
    {
        if (! method_exists($this, 'handle')) {
            throw new LogicException(static::class . ' has no handle() method.');
        }

        $handler = BoundMethod::of(new ReflectionMethod($this, 'handle'));

        return $handler->returns !== 'void' ? $handler : throw new LogicException(static::class . '::handle() answers the value it reads.');
    }

    /**
     * @internal
     *
     * @return list<Field>
     */
    public function inputs(): array
    {
        return $this->handler()->inputs;
    }

    /**
     * @internal
     *
     * @return class-string<Resource>
     */
    final public function resource(): string
    {
        return $this->resource;
    }

    /** @internal */
    final public function needsRecord(): bool
    {
        return $this->handler()->record !== null;
    }

    protected function user(): ?NoerdUser
    {
        return $this->user;
    }
}
