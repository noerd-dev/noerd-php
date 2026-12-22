<?php

declare(strict_types=1);

namespace Noerd\Resources;

use InvalidArgumentException;
use Noerd\Resources\Definition\ResourceDefinition;
use Noerd\Resources\Definition\ResourceDefinitionLoader;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Definition\TableFields;

/**
 * The resources of the installation and the extensions other modules add to them.
 */
final class ResourceRegistry
{
    public const EVERY = '*';

    /** @var array<string, class-string<Resource>|Resource> */
    private array $resources = [];

    /** @var array<string, ResourceDefinition> */
    private array $definitions = [];

    /** @var array<string, Resource> */
    private array $instances = [];

    private readonly ResourceDirectory $directory;

    /** @var array<string, list<class-string<ResourceExtension>|ResourceExtension>> */
    private array $extensions = [];

    /** @var list<class-string<ResourceExtensionFactory>|ResourceExtensionFactory> */
    private array $factories = [];

    /** @var array<string, list<ResourceExtension>> */
    private array $madeExtensions = [];

    public function __construct(?ResourceDirectory $directory = null)
    {
        $this->directory = $directory ?? new ResourceDirectory();
    }

    /**
     * Register a resource beside the ones the directory finds.
     *
     * @internal
     *
     * @param  class-string<Resource>|Resource  $resource
     * @param  array<string, mixed>|ResourceDefinition|null  $definition
     */
    public function register(string|Resource $resource, ?string $key = null, array|ResourceDefinition|null $definition = null): void
    {
        if (is_array($definition)) {
            $definition = ResourceDefinitionLoader::fromArray(
                $key ?? throw new InvalidArgumentException('A resource registered with a definition names its key.'),
                $definition,
                '(inline)',
                is_string($resource) ? $resource : $resource::class,
            );
        }

        $key ??= $definition->key ?? $this->keyOfClass($resource);

        $this->resources[$key] = $resource;
        unset($this->instances[$key], $this->madeExtensions[$key]);
        TableFields::forget();

        if ($definition !== null) {
            $this->definitions[$key] = $definition;
        } else {
            unset($this->definitions[$key]);
        }
    }

    /** @internal */
    public function forget(string $key): void
    {
        unset($this->resources[$key], $this->definitions[$key], $this->instances[$key], $this->madeExtensions[$key]);
        TableFields::forget();
    }

    /**
     * Extend a type another module owns; the type may be registered later.
     *
     * @param  class-string<ResourceExtension>|ResourceExtension|class-string<ResourceExtensionFactory>|ResourceExtensionFactory  $extension
     */
    public function extend(string $key, string|ResourceExtension|ResourceExtensionFactory $extension): void
    {
        if ($key === self::EVERY) {
            if ($extension instanceof ResourceExtension || (is_string($extension) && ! is_a($extension, ResourceExtensionFactory::class, true))) {
                throw new InvalidArgumentException('Only a ResourceExtensionFactory extends every resource.');
            }

            $this->factories[] = $extension;
            $this->madeExtensions = [];

            return;
        }

        $this->extensions[$key][] = $extension;
    }

    public function has(string $key): bool
    {
        return isset($this->resources[$key]) || isset($this->definitions[$key]) || $this->directory->has($key);
    }

    public function get(string $key): Resource
    {
        if (isset($this->instances[$key])) {
            return $this->instances[$key];
        }

        $definition = $this->definitions[$key] ?? $this->directory->get($key);

        if (isset($this->resources[$key])) {
            $resource = $this->instance($this->resources[$key]);
        } elseif ($definition !== null) {
            $resource = app($definition->resource);
        } else {
            throw new InvalidArgumentException("No resource [{$key}] is registered.");
        }

        if ($definition !== null && ! $resource->hasDefinition()) {
            $resource->useDefinition($definition);
        }

        return $this->instances[$key] = $resource;
    }

    public function byPlural(string $plural): ?Resource
    {
        foreach ($this->resources + $this->definitions as $key => $resource) {
            if ($this->get($key)->plural() === $plural) {
                return $this->get($key);
            }
        }

        $key = $this->directory->keyOfPlural($plural);

        return $key === null ? null : $this->get($key);
    }

    /**
     * The type of the model class, else of its nearest parent class.
     *
     * @param  class-string  $modelClass
     *
     * @throws InvalidArgumentException while several types claim it
     */
    public function forModel(string $modelClass): ?Resource
    {
        $owners = $this->claimsOf($modelClass);

        if (count($owners) > 1) {
            throw new InvalidArgumentException(sprintf(
                'The resources [%s] all claim [%s]: let all but one answer ownsModel() with false.',
                implode(', ', array_map(static fn(Resource $resource): string => $resource->key(), $owners)),
                $owners[0]->modelClass(),
            ));
        }

        return $owners[0] ?? null;
    }

    /**
     * Every type that claims the model class, where forModel() would refuse.
     *
     * @param  class-string  $modelClass
     * @return list<Resource>
     */
    public function claimsOf(string $modelClass): array
    {
        for ($class = $modelClass; $class !== false; $class = get_parent_class($class)) {
            $owners = array_values(array_filter(
                $this->all(),
                static fn(Resource $resource): bool => $resource->modelClass() === $class && $resource->ownsModel(),
            ));

            if ($owners !== []) {
                return $owners;
            }
        }

        return [];
    }

    /**
     * @return array<string, Resource>
     */
    public function all(): array
    {
        $resources = [];
        foreach ($this->keys() as $key) {
            $resources[$key] = $this->get($key);
        }

        return $resources;
    }

    /**
     * @return array<string, ResourceDefinition>
     */
    public function definitions(): array
    {
        return [...$this->directory->all(), ...$this->definitions];
    }

    /**
     * @return class-string<\Illuminate\Database\Eloquent\Model>
     *
     * @throws InvalidArgumentException
     */
    public function modelOf(string $key): string
    {
        if ($key !== '' && isset($this->definitions()[$key])) {
            return $this->definitions()[$key]->model;
        }

        if ($key !== '' && isset($this->resources[$key])) {
            return $this->get($key)->modelClass();
        }

        throw new InvalidArgumentException("No resource [{$key}] is registered.");
    }

    /**
     * The morph class the records are stored under in a polymorphic column.
     *
     * @throws InvalidArgumentException
     */
    public function morphOf(string $key): string
    {
        $model = $this->modelOf($key);

        return (new $model())->getMorphClass();
    }

    /**
     * The key of the one type of exactly this model class, else null; forModel() asks the parent classes too.
     */
    public function keyOfModel(string $modelClass): ?string
    {
        $owners = [];
        $all = [];

        foreach ($this->definitions() as $key => $definition) {
            if (mb_ltrim($definition->model, '\\') === mb_ltrim($modelClass, '\\')) {
                $all[] = $key;

                if ($definition->ownsModel) {
                    $owners[] = $key;
                }
            }
        }

        $keys = $owners !== [] ? $owners : $all;

        return count($keys) === 1 ? $keys[0] : null;
    }

    /**
     * @param  class-string<Resource>|string  $resource
     */
    public function keyOf(string $resource): string
    {
        if ($this->has($resource)) {
            return $resource;
        }

        $class = mb_ltrim($resource, '\\');
        $keys = $this->directory->keysOfResource($class);

        foreach ($this->definitions as $key => $definition) {
            if (mb_ltrim($definition->resource, '\\') === $class) {
                $keys[] = $key;
            }
        }

        foreach ($this->resources as $key => $registered) {
            if ((is_string($registered) ? mb_ltrim($registered, '\\') : $registered::class) === $class) {
                $keys[] = $key;
            }
        }

        $keys = array_values(array_unique($keys));

        return match (count($keys)) {
            1 => $keys[0],
            0 => throw new InvalidArgumentException("No resource [{$resource}] is registered."),
            default => throw new InvalidArgumentException("[{$resource}] is the class of several resources (" . implode(', ', $keys) . '): name the key.'),
        };
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_values(array_unique([
            ...array_keys($this->directory->all()),
            ...array_keys($this->definitions),
            ...array_keys($this->resources),
        ]));
    }

    /**
     * The extensions of a type that count for the tenant.
     *
     * @return list<ResourceExtension>
     */
    public function extensionsOf(string $key): array
    {
        return array_values(array_filter(
            $this->allExtensionsOf($key),
            static fn(ResourceExtension $extension): bool => $extension->appliesTo(),
        ));
    }

    /**
     * Every extension of a type, whatever tenant it counts for.
     *
     * @return list<ResourceExtension>
     */
    public function allExtensionsOf(string $key): array
    {
        $extensions = [];

        foreach ($this->extensions[$key] ?? [] as $index => $extension) {
            $extensions[] = is_string($extension) ? $this->extensions[$key][$index] = app($extension) : $extension;
        }

        return [...$extensions, ...$this->madeExtensionsOf($key)];
    }

    /**
     * @return list<ResourceExtension>
     */
    private function madeExtensionsOf(string $key): array
    {
        if ($this->factories === [] || ! $this->has($key)) {
            return [];
        }

        if (! isset($this->madeExtensions[$key])) {
            $resource = $this->get($key);
            $made = [];

            foreach ($this->factories as $index => $factory) {
                if (is_string($factory)) {
                    $factory = $this->factories[$index] = app($factory);
                }

                if (($extension = $factory->extensionFor($resource)) !== null) {
                    $made[] = $extension;
                }
            }

            $this->madeExtensions[$key] = $made;
        }

        return $this->madeExtensions[$key];
    }

    /**
     * @param  class-string<Resource>|Resource  $resource
     */
    private function instance(string|Resource $resource): Resource
    {
        return is_string($resource) ? app($resource) : $resource;
    }

    /**
     * @param  class-string<Resource>|Resource  $resource
     */
    private function keyOfClass(string|Resource $resource): string
    {
        $instance = $this->instance($resource);

        if ($instance->hasDefinition()) {
            return $instance->key();
        }

        $keys = $this->directory->keysOfResource($instance::class);

        return count($keys) === 1 ? $keys[0] : $instance->key();
    }
}
