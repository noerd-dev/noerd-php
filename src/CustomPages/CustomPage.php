<?php

declare(strict_types=1);

namespace Noerd\CustomPages;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use Noerd\Contracts\NamesYaml;
use Noerd\Helpers\PackageYaml;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use ReflectionClass;

/**
 * The server side of a page that is no list, detail or dialog: its props, and its methods marked #[Tool].
 */
abstract class CustomPage implements NamesYaml
{
    /**
     * The resource of the record the page shows; null for a page without one.
     *
     * @var class-string<Resource>|null
     */
    protected ?string $resource = null;

    /**
     * Further resources the page lists or writes, besides the one of its record.
     *
     * @var list<class-string<Resource>>
     */
    protected array $resources = [];

    protected ?string $yaml = null;

    private ?ResourceContext $context = null;

    /** @var array{message: string|null, url: string|null}|null */
    private ?array $answered = null;

    /**
     * The prefix of its tools (`CustomerFile` becomes `customer_file`).
     */
    final public static function key(): string
    {
        return Str::snake(class_basename(static::class));
    }

    /**
     * The YAML of the page, by default named after the class.
     *
     * @throws LogicException
     */
    final public function yaml(): string
    {
        if ($this->yaml !== null) {
            return $this->yaml;
        }

        $name = Str::kebab(class_basename(static::class));

        return PackageYaml::component(static::class, 'custom', $name) ?? throw new LogicException(sprintf(
            'The custom page %s has no YAML: add app-configs/{app}/custom/%s.yml to %s.',
            static::class,
            $name,
            PackageYaml::packageRoot(static::class) ?? 'its package',
        ));
    }

    /**
     * What the page starts with, besides its tools and resources (`custom`).
     *
     * @param  array<string, mixed>  $query  what its address names
     * @return array<string, mixed>
     */
    public function props(?Model $record, array $query = []): array
    {
        return [];
    }

    /**
     * @internal
     *
     * @return class-string<Resource>|null
     */
    final public function resource(): ?string
    {
        return $this->resource;
    }

    /**
     * @internal
     *
     * @return list<class-string<Resource>>
     */
    final public function pageResources(): array
    {
        return array_values(array_unique([...($this->resource === null ? [] : [$this->resource]), ...$this->resources]));
    }

    /**
     * The methods marked #[Tool], by their snake_case name.
     *
     * @internal
     *
     * @return array<string, CustomPageTool>
     *
     * @throws LogicException
     */
    final public function tools(): array
    {
        $tools = [];

        foreach ((new ReflectionClass($this))->getMethods() as $method) {
            $tool = CustomPageTool::of($method);

            if ($tool === null) {
                continue;
            }

            if ($this->resource !== null && in_array(CustomPageTool::RECORD, array_column($tool->inputs(), 'name'), true)) {
                throw new LogicException(sprintf('%s::%s() names a parameter [%s], which is the record of the page on every channel.', static::class, $tool->method->method, CustomPageTool::RECORD));
            }

            $tools[$tool->name] = $tool;
        }

        return $tools;
    }

    /** @internal */
    final public function within(ResourceContext $context): static
    {
        $this->context = $context;

        return $this;
    }

    /**
     * What the last tool told with `answer()`, forgotten once read.
     *
     * @internal
     *
     * @return array{message: string|null, url: string|null}|null
     */
    final public function pullAnswer(): ?array
    {
        [$answered, $this->answered] = [$this->answered, null];

        return $answered;
    }

    /**
     * Tell the person once what the tool did; a relative `url` is the page the screen goes on to.
     */
    final protected function answer(?string $message = null, ?string $url = null): void
    {
        $this->answered = ['message' => $message, 'url' => $url];
    }

    /**
     * The person and tenant of the call, nested: read and write records through the ResourceGateway with it.
     */
    protected function context(): ResourceContext
    {
        return ($this->context ?? throw new LogicException(static::class . ' runs only through the CustomPageGateway.'))->nested();
    }

    protected function user(): ?NoerdUser
    {
        return $this->context?->user;
    }
}
