<?php

declare(strict_types=1);

namespace Noerd\Resources;

use ArrayAccess;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use JsonSerializable;
use LogicException;

/**
 * A record of the static resource API: its read shape, changed only through the gateway.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements Arrayable<string, mixed>
 */
final class Record implements Arrayable, ArrayAccess, JsonSerializable
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        public readonly string $type,
        private readonly ResourceContext $context,
        private Model $model,
        private array $values,
    ) {}

    public function __get(string $path): mixed
    {
        return $this->get($path);
    }

    public function __isset(string $path): bool
    {
        return $this->get($path) !== null;
    }

    public static function read(string $type, ResourceContext $context, Model $model): self
    {
        return new self($type, $context, $model, app(ResourceGateway::class)->values($type, $context, $model));
    }

    public function id(): int|string
    {
        return $this->model->getKey();
    }

    /**
     * The model behind it, to hand to a domain service; never written past the gateway.
     */
    public function model(): Model
    {
        return $this->model;
    }

    public function get(string $path, mixed $default = null): mixed
    {
        return data_get($this->values, $path, $default);
    }

    /**
     * Changes the fields sent; a record changed by someone else since it was read is refused.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(array $data): self
    {
        if (array_key_exists(ResourceGateway::VERSION, $this->values) && ! array_key_exists(ResourceGateway::VERSION, $data)) {
            $data[ResourceGateway::VERSION] = $this->values[ResourceGateway::VERSION];
        }

        return $this->take(app(ResourceGateway::class)->update($this->type, $this->context, $this->id(), $data));
    }

    public function delete(): void
    {
        app(ResourceGateway::class)->delete($this->type, $this->context, $this->id());
    }

    /**
     * Runs an action or a dialog of the type on this record and reads the record again where that is possible.
     *
     * @param  array<string, mixed>  $data
     */
    public function act(string $action, array $data = []): Answer
    {
        $resourceGateway = app(ResourceGateway::class);
        $answer = $resourceGateway->act($this->type, $action, $this->context, $this->id(), $data);

        if ($resourceGateway->mayRead($this->type, $this->context)) {
            try {
                $this->refresh();
            } catch (ModelNotFoundException) {
                // The step removed the record: it keeps its last values.
            }
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function lookup(string $lookup, array $parameters = []): mixed
    {
        return app(ResourceGateway::class)->lookup($this->type, $lookup, $this->context, $this->id(), $parameters);
    }

    public function refresh(): self
    {
        return $this->take(app(ResourceGateway::class)->get($this->type, $this->context, $this->id()));
    }

    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->values;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->get((string) $offset) !== null;
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->get((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('A record changes only through update().');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('A record changes only through update().');
    }

    private function take(Model $model): self
    {
        $this->model = $model;
        $this->values = app(ResourceGateway::class)->written($this->type, $this->context, $model);

        return $this;
    }
}
