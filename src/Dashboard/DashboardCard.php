<?php

declare(strict_types=1);

namespace Noerd\Dashboard;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Presenters\LinkResolver;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Services\CountResolverService;
use Noerd\Services\ScreenAccessService;
use Noerd\Services\TenantContextService;

/**
 * One tile of a dashboard; a card whose route is not registered is left out.
 */
final class DashboardCard
{
    private ?string $icon = null;

    private ?string $image = null;

    private mixed $value = null;

    /** @var array<string, mixed>|null */
    private ?array $target = null;

    private bool|Closure $accent = false;

    private bool $hiddenWhenEmpty = false;

    private function __construct(private readonly string $title) {}

    public static function make(string $title): self
    {
        return new self($title);
    }

    /**
     * The card of a dashboard YAML.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromYaml(array $config): self
    {
        $card = new self((string) ($config['title'] ?? ''));
        $card->icon = is_string($config['icon'] ?? null) ? $config['icon'] : null;
        $card->accent = ($config['accent'] ?? false) === true;
        $card->hiddenWhenEmpty = ($config['hideWhenEmpty'] ?? false) === true;

        if (isset($config['route']) || isset($config['url'])) {
            $arguments = LinkResolver::arguments(is_array($config['arguments'] ?? null) ? $config['arguments'] : [], ['userId' => NoerdAuth::id()]);
            $card->target = ['in' => 'page', ...array_intersect_key($config, ['route' => true, 'url' => true, 'in' => true]), 'arguments' => $arguments];
        }

        if (isset($config['count'])) {
            $card->value = static fn(): mixed => app(CountResolverService::class)->ofShell($config['count']);
        }

        return $card;
    }

    /**
     * A Lucide icon or a registered icon of a module.
     */
    public function icon(string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function image(string $url): self
    {
        $this->image = $url;

        return $this;
    }

    /**
     * A closure runs in the tenant the person works in; without a tenant the card has no figure.
     */
    public function value(mixed $value): self
    {
        $this->value = $value;

        return $this;
    }

    /**
     * Count the records of a resource the person may list.
     *
     * @param  array<string, mixed>  $filters
     */
    public function count(string $resource, array $filters = []): self
    {
        $this->value = static function () use ($resource, $filters): ?int {
            try {
                return app(ResourceGateway::class)->query($resource, ResourceContext::screen(), filters: $filters)->count();
            } catch (AuthorizationException) {
                return null;
            }
        };

        return $this;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function route(string $name, array $arguments = []): self
    {
        $this->target = ['route' => $name, 'arguments' => $arguments, 'in' => 'page'];

        return $this;
    }

    /**
     * Show the page of a named route above the dashboard.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function modal(string $name, array $arguments = []): self
    {
        $this->target = ['route' => $name, 'arguments' => $arguments];

        return $this;
    }

    public function external(string $url): self
    {
        $this->target = ['url' => $url, 'in' => 'tab'];

        return $this;
    }

    /**
     * Set the card off from the others; a closure runs in the tenant like value().
     */
    public function accent(bool|Closure $accent = true): self
    {
        $this->accent = $accent;

        return $this;
    }

    /**
     * Leave the card out while its figure is empty or zero.
     */
    public function hideWhenEmpty(bool $hide = true): self
    {
        $this->hiddenWhenEmpty = $hide;

        return $this;
    }

    /**
     * @return array{title: string, icon: string|null, image: string|null, value: string|null, accent: bool, link: array{url: string, modal: bool, newTab: bool}|null}|null
     */
    public function toArray(): ?array
    {
        if (isset($this->target['route']) && ! app(ScreenAccessService::class)->allowsRoute($this->target['route'])) {
            return null;
        }

        $link = $this->target === null ? null : LinkResolver::fromYaml($this->target);

        if ($this->target !== null && $link === null) {
            return null;
        }

        $figure = $this->inTenant($this->value);

        if ($this->hiddenWhenEmpty && DashboardCardValue::isEmpty($figure)) {
            return null;
        }

        return [
            'title' => __($this->title),
            'icon' => $this->icon,
            'image' => $this->image,
            'value' => DashboardCardValue::format($figure),
            'accent' => (bool) $this->inTenant($this->accent),
            'link' => $link,
        ];
    }

    private function inTenant(mixed $value): mixed
    {
        if (! $value instanceof Closure) {
            return $value;
        }

        $tenantId = TenantHelper::currentTenantId();

        return $tenantId === null ? null : TenantContextService::run($tenantId, fn(): mixed => $value());
    }
}
