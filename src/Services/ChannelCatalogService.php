<?php

declare(strict_types=1);

namespace Noerd\Services;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use LogicException;
use Noerd\CustomPages\CustomPage;
use Noerd\CustomPages\CustomPageGateway;
use Noerd\CustomPages\CustomPageTool;
use Noerd\Data\ChannelCall;
use Noerd\Data\Screen;
use Noerd\Enums\OutsideChannels;
use Noerd\Enums\ScreenKind;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Http\DialogRoutes;
use Noerd\Http\ResourceRoutes;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Dialog;
use Noerd\Resources\DialogGateway;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceList;
use Noerd\Resources\ResourceLookup;
use Noerd\Resources\ResourceRegistry;
use Noerd\Settings\SettingsRegistry;
use Throwable;

/**
 * What the screens, the REST API and module channels offer, by the same rules a call meets.
 */
final class ChannelCatalogService
{
    private const SCREEN_ROUTES = [
        'list' => ['index'],
        'get' => ['show'],
        'create' => ['create', 'store'],
        'update' => ['edit', 'update'],
        'delete' => ['destroy'],
    ];

    /** @var array<string, Closure(Resource, Operation|ResourceAction|ResourceLookup): string> */
    private array $namers = [];

    /** @var array<string, Closure(CustomPage, CustomPageTool): string> */
    private array $customNamers = [];

    /** @var array<string, Closure(Dialog): string> */
    private array $dialogNamers = [];

    /** @var array<string, list<Closure(?NoerdUser, ?int): list<ChannelCall>>> */
    private array $extensions = [];

    /** @var array<string, list<Closure(ChannelCall, NoerdUser, int): bool>> */
    private array $restrictions = [];

    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly SettingsRegistry $settings,
        private readonly CustomPageDirectoryService $customPageDirectoryService,
        private readonly CustomPageGateway $customPageGateway,
    ) {
        // The REST API serves the records of the resources only: no custom page or dialog has a call there.
        $this->name(ResourceContext::API, self::restCall(...));
    }

    /**
     * The tenant whose YAMLs count when none is named: the first of the installation.
     */
    public static function yamlTenant(): ?int
    {
        $id = NoerdTenant::query()->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Name how a client calls an operation or action on the channel.
     *
     * @param  Closure(Resource, Operation|ResourceAction|ResourceLookup): string  $namer
     */
    public function name(string $channel, Closure $namer): void
    {
        $this->namers[$channel] = $namer;
    }

    /**
     * How a client calls the operation, action or lookup on a channel other than the screen; null for a channel nobody serves.
     */
    public function nameOf(string $channel, Resource $resource, Operation|ResourceAction|ResourceLookup $what): ?string
    {
        $namer = $this->namers[$channel] ?? null;

        return $namer === null ? null : $namer($resource, $what);
    }

    /**
     * Name how a client calls a tool of a custom page on the channel.
     *
     * @param  Closure(CustomPage, CustomPageTool): string  $namer
     */
    public function nameCustom(string $channel, Closure $namer): void
    {
        $this->customNamers[$channel] = $namer;
    }

    /**
     * Name how a client runs a dialog without a resource on the channel.
     *
     * @param  Closure(Dialog): string  $namer
     */
    public function nameDialog(string $channel, Closure $namer): void
    {
        $this->dialogNamers[$channel] = $namer;
    }

    /**
     * Add calls of the channel beside those of the resources.
     *
     * @param  Closure(?NoerdUser, ?int): list<ChannelCall>  $calls
     */
    public function extend(string $channel, Closure $calls): void
    {
        $this->extensions[$channel][] = $calls;
    }

    /**
     * Narrow what a person gets on the channel.
     *
     * @param  Closure(ChannelCall, NoerdUser, int): bool  $allows
     */
    public function restrict(string $channel, Closure $allows): void
    {
        $this->restrictions[$channel][] = $allows;
    }

    /**
     * @return list<string>
     */
    public function channels(): array
    {
        return [ResourceContext::SCREEN, ...array_keys($this->namers)];
    }

    /**
     * Everything a client could do, or with a person only what they may in the tenant.
     *
     * @param  list<string>|null  $channels  null: every channel
     * @return list<ChannelCall>
     */
    public function calls(?NoerdUser $user = null, ?int $tenantId = null, ?array $channels = null, ?string $resource = null): array
    {
        $yamlTenant = $tenantId ?? self::yamlTenant();
        $calls = [];

        foreach (array_values(array_intersect($this->channels(), $channels ?? $this->channels())) as $channel) {
            foreach ($this->registry->all() as $type) {
                if ($resource === null || $type->key() === $resource) {
                    array_push($calls, ...$this->resourceCalls($type, $channel, $user, $yamlTenant));
                }
            }

            if ($channel === ResourceContext::SCREEN) {
                array_push($calls, ...$this->settingsPages($user, $yamlTenant));
            }

            array_push($calls, ...$this->customCalls($channel, $user, $yamlTenant));
            array_push($calls, ...$this->dialogCalls($channel, $user, $yamlTenant));

            foreach ($this->extensions[$channel] ?? [] as $extension) {
                array_push($calls, ...$extension($user, $tenantId));
            }
        }

        if ($user !== null && $tenantId !== null) {
            $calls = array_filter($calls, fn(ChannelCall $call): bool => array_all($this->restrictions[$call->channel] ?? [], fn(Closure $allows): bool => $allows($call, $user, $tenantId)));
        }

        return array_values(array_filter($calls, fn(ChannelCall $call): bool => $resource === null || $call->resource === $resource));
    }

    /**
     * The routes that write outside the resources, by reason.
     *
     * @return array<string, list<string>>
     */
    public function outsideChannels(): array
    {
        $routes = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            $reason = OutsideChannels::of($route);

            if ($reason !== null && array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== []) {
                $routes[$reason->label()][] = (string) ($route->getName() ?? $route->uri());
            }
        }

        return array_map(fn(array $names): array => array_values(array_unique($names)), $routes);
    }

    private static function restCall(Resource $resource, Operation|ResourceAction|ResourceLookup $what): string
    {
        $base = mb_trim((string) config('noerd.resources.api.prefix', 'api/resources'), '/') . '/' . $resource->plural();

        if (! $what instanceof Operation) {
            throw new LogicException('The REST API serves records only, never the step ' . $what->name . '.');
        }

        return match ($what) {
            Operation::List => 'GET ' . $base,
            Operation::Get => 'GET ' . $base . '/{id}',
            Operation::Create => 'POST ' . $base,
            Operation::Update => 'PUT ' . $base . '/{id}',
            Operation::Delete => 'DELETE ' . $base . '/{id}',
        };
    }

    /**
     * The page of every custom page and its tools.
     *
     * @return list<ChannelCall>
     */
    private function customCalls(string $channel, ?NoerdUser $user, ?int $tenantId): array
    {
        $namer = $this->customNamers[$channel] ?? null;
        $bases = $channel === ResourceContext::SCREEN ? $this->customRoutes() : [];
        $calls = [];

        if ($channel !== ResourceContext::SCREEN && $namer === null) {
            return [];
        }

        foreach ($this->customPageDirectoryService->all() as $key => $class) {
            $base = $bases[$class] ?? null;
            $tools = $channel === ResourceContext::SCREEN && $base === null ? null : $this->customTools($key, $channel, $user, $tenantId);

            if ($tools === null) {
                continue;
            }

            $custom = $this->customPageDirectoryService->get($key);

            if ($base !== null) {
                $calls[] = new ChannelCall($channel, $base, null, 'page', 'page', owner: $class, custom: $key);
            }

            foreach ($tools as $tool) {
                $call = $base === null ? $namer($custom, $tool) : $base . '.tool';
                $calls[] = new ChannelCall($channel, $call, null, 'tool', $tool->name, $tool->description, owner: $class, custom: $key);
            }
        }

        return $calls;
    }

    /**
     * The tools of a custom page on the channel, or null while the page is not there for the client.
     *
     * @return array<string, CustomPageTool>|null
     */
    private function customTools(string $key, string $channel, ?NoerdUser $user, ?int $tenantId): ?array
    {
        try {
            if ($user !== null) {
                return $this->customPageGateway->tools($key, new ResourceContext((int) $tenantId, $channel, user: $user));
            }

            if (! $this->customPageGateway->opensOn($key, $channel)) {
                return null;
            }

            return array_filter($this->customPageDirectoryService->get($key)->tools(), fn(CustomPageTool $tool): bool => $tool->runsOn($channel));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The dialogs without a resource: their page on the screen, their call on the other channels.
     *
     * @return list<ChannelCall>
     */
    private function dialogCalls(string $channel, ?NoerdUser $user, ?int $tenantId): array
    {
        $namer = $this->dialogNamers[$channel] ?? null;
        $dialogGateway = app(DialogGateway::class);
        $calls = [];

        if ($channel !== ResourceContext::SCREEN && $namer === null) {
            return [];
        }

        foreach (app(ResourceDirectory::class)->standaloneDialogs() as $name => $class) {
            $call = $channel === ResourceContext::SCREEN ? DialogRoutes::nameOf($class) : null;
            $offered = $user === null
                ? $dialogGateway->opensOn($name, $channel)
                : $dialogGateway->offers($name, new ResourceContext((int) $tenantId, $channel, user: $user));

            if (! $offered || ($channel === ResourceContext::SCREEN && $call === null)) {
                continue;
            }

            $dialog = app($class);
            $apps = app(ScreenAccessService::class)->ruleOf('dialog', $dialog->yaml())->apps ?? [];
            $calls[] = new ChannelCall($channel, $call ?? $namer($dialog), null, 'dialog', $name, $dialog->description(), owner: $class, apps: $apps, dialog: $name);
        }

        return $calls;
    }

    /**
     * The route name base of every custom page of `Route::noerd()`, by its class.
     *
     * @return array<class-string<CustomPage>, string>
     */
    private function customRoutes(): array
    {
        $bases = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            $screen = Screen::fromRoute($route);

            if ($screen?->kind === ScreenKind::Custom && $screen->owner !== null && $screen->base !== null && Router::has($screen->base)) {
                $bases[$screen->owner] ??= $screen->base;
            }
        }

        return $bases;
    }

    /**
     * @return list<ChannelCall>
     */
    private function resourceCalls(Resource $resource, string $channel, ?NoerdUser $user, ?int $tenantId): array
    {
        $context = new ResourceContext($tenantId ?? 0, $channel, user: $user);

        if (! $resource->opensChannel($channel) || ($user !== null && ! $resource->reachableBy($context))) {
            return [];
        }

        $base = $channel === ResourceContext::SCREEN ? ResourceRoutes::baseOf($resource->key()) : null;

        if ($channel === ResourceContext::SCREEN && $base === null) {
            return [];
        }

        $calls = [];

        foreach ($resource->operations() as $operation) {
            $call = $base === null
                ? ($resource->offersOn($operation, $context) ? ($this->namers[$channel])($resource, $operation) : null)
                : $this->screenRoute($resource, $base, $operation);

            if ($call !== null && ($user === null || $this->permits($resource, $context, $operation))) {
                $calls[] = new ChannelCall($channel, $call, $resource->key(), $operation->value, $operation->value, $resource->hint($operation));
            }
        }

        foreach ($this->actions($resource, $context) as $action) {
            if ($user === null || $resource->permitsAction($action, $context)) {
                $kind = $action->opensDialog() ? 'dialog' : 'action';
                $call = $base === null ? ($this->namers[$channel])($resource, $action) : ($action->opensDialog() ? ($action->needsRecord ? "{$base}.dialog.store" : "{$base}.type-dialog.store") : "{$base}.action");
                $calls[] = new ChannelCall($channel, $call, $resource->key(), $kind, $action->name, $action->description);
            }
        }

        foreach ($base === null ? app(ResourceGateway::class)->lookups($resource->key(), $context) : [] as $lookup) {
            if ($user === null || $this->permits($resource, $context, $lookup->permission())) {
                $calls[] = new ChannelCall($channel, ($this->namers[$channel])($resource, $lookup), $resource->key(), 'lookup', $lookup->name, $lookup->description);
            }
        }

        return $calls;
    }

    /**
     * The page of the operation, or the write a page of its own posts to.
     */
    private function screenRoute(Resource $resource, string $base, Operation $operation): ?string
    {
        if ($operation === Operation::Delete && $this->offersBulkDelete($resource) && Router::has("{$base}.bulk")) {
            return Router::has("{$base}.destroy") && $resource->opensDetail(ResourceContext::SCREEN) === true ? "{$base}.destroy" : "{$base}.bulk";
        }

        $opens = $operation === Operation::List ? $resource->opensList(ResourceContext::SCREEN) : $resource->opensDetail(ResourceContext::SCREEN);

        if ($opens === false) {
            return null;
        }

        foreach (self::SCREEN_ROUTES[$operation->value] as $page) {
            if (Router::has("{$base}.{$page}")) {
                return "{$base}.{$page}";
            }
        }

        return null;
    }

    /**
     * Whether the list deletes its ticked rows, as a list without a form does.
     */
    private function offersBulkDelete(Resource $resource): bool
    {
        return $resource->opensList(ResourceContext::SCREEN) === true
            && ResourceList::offersBulkDelete(StaticConfigHelper::getListConfig((string) $resource->listYaml()));
    }

    /**
     * @return list<ChannelCall>
     */
    private function settingsPages(?NoerdUser $user, ?int $tenantId): array
    {
        $pages = $this->settingsRoutes();
        $calls = [];

        foreach ($this->settings->keys() as $key) {
            $route = $pages[$key] ?? null;

            if ($route === null || ! $this->settings->get($key)->opensChannel(ResourceContext::SCREEN)) {
                continue;
            }

            foreach (['get' => false, 'update' => true] as $name => $write) {
                if ($user === null || $this->actingAs($user, (int) $tenantId, fn(): bool => $this->settings->get($key)->permitted($write, $user))) {
                    $calls[] = new ChannelCall(ResourceContext::SCREEN, $route, null, $name, $name, settings: $key);
                }
            }
        }

        return $calls;
    }

    /**
     * @return array<string, string>
     */
    private function settingsRoutes(): array
    {
        $pages = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            $settings = Screen::fromRoute($route)?->settings;

            if ($settings !== null && $route->getName() !== null && in_array('GET', $route->methods(), true)) {
                $pages[$settings] ??= $route->getName();
            }
        }

        return $pages;
    }

    /**
     * @return list<ResourceAction>
     */
    private function actions(Resource $resource, ResourceContext $context): array
    {
        return app(ResourceGateway::class)->actions($resource->key(), $context);
    }

    private function permits(Resource $resource, ResourceContext $context, Operation $operation): bool
    {
        return $resource->reachableBy($context, $operation) && $resource->permittedFor($operation, $context);
    }

    /**
     * Run a check as the person in the tenant, then restore who was signed in.
     *
     * @param  Closure(): bool  $check
     */
    private function actingAs(NoerdUser $user, int $tenantId, Closure $check): bool
    {
        $guard = NoerdAuth::guard();
        $before = $guard->user();
        $guard->setUser($user);

        try {
            return TenantContextService::run($tenantId, $check);
        } catch (Throwable) {
            return false;
        } finally {
            if ($before instanceof Authenticatable) {
                $guard->setUser($before);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }
}
