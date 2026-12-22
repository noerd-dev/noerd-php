<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Support\Facades\Route;
use Noerd\Contracts\NamesYaml;
use Noerd\Data\Screen;
use Noerd\Data\ScreenAccess;
use Noerd\Enums\ScreenAccessVerdict;
use Noerd\Enums\ScreenKind;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\ComponentNaming;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Settings\SettingsRegistry;
use Throwable;

/**
 * Whether a person may use a screen, by the `apps:` / `access:` of its owner app's YAML, on every channel.
 *
 * @internal
 */
final class ScreenAccessService
{
    /**
     * @param  'list'|'detail'|'dialog'|'settings'|'custom'|'dashboard'  $viewType
     */
    public function ruleOf(string $viewType, ?string $component): ?ScreenAccess
    {
        $path = $this->pathOf($viewType, $component);

        return $path === null ? null : ScreenAccess::of(StaticConfigHelper::parseYamlFile($path));
    }

    /**
     * The rules a YAML adds to a path; a dialog narrows the screen that opens it.
     *
     * @param  'list'|'detail'|'dialog'|'settings'|'custom'|'dashboard'  $viewType
     * @return list<ScreenAccess|null>
     */
    public function narrowingRulesOf(string $viewType, string $component): array
    {
        $path = $this->pathOf($viewType, $component);

        if ($path === null) {
            return [];
        }

        $config = StaticConfigHelper::parseYamlFile($path);

        return ScreenAccess::namedIn($config) ? [ScreenAccess::of($config)] : [];
    }

    /**
     * @param  'list'|'detail'|'dialog'|'settings'|'custom'|'dashboard'  $viewType
     */
    public function pathOf(string $viewType, ?string $component): ?string
    {
        $owner = $component === null ? null : ComponentNaming::ownerApp($component);

        return $owner === null ? null : StaticConfigHelper::resolveConfigPath($owner, $viewType, $component);
    }

    /**
     * @return list<ScreenAccess|null>
     */
    public function rulesOf(Screen $screen): array
    {
        try {
            return match ($screen->kind) {
                ScreenKind::List, ScreenKind::Detail => [$this->resourceRule($screen->resource, $screen->kind === ScreenKind::List)],
                default => [$this->ruleOf($screen->kind->value, $this->componentOf($screen))],
            };
        } catch (Throwable $exception) {
            self::reportOnce($exception);

            return [null];
        }
    }

    /**
     * Whether the screen has its YAML: without one it is no page (404).
     */
    public function hasYaml(Screen $screen): bool
    {
        try {
            $resource = $screen->ofResource() ? $this->resourceOf($screen->resource) : null;

            return $resource !== null
                ? $this->pathOf('list', $resource->listYaml()) !== null || $this->pathOf('detail', $resource->detailYaml()) !== null
                : $this->pathOf($screen->kind->value, $this->componentOf($screen)) !== null;
        } catch (Throwable $exception) {
            self::reportOnce($exception);

            return false;
        }
    }

    /**
     * Whether the `channels:` of its YAML name the screen.
     */
    public function opensOnScreen(Screen $screen): bool
    {
        try {
            $resource = $screen->ofResource() ? $this->resourceOf($screen->resource) : null;

            if ($resource !== null) {
                return ($screen->kind === ScreenKind::List ? $resource->opensList(ResourceContext::SCREEN) : $resource->opensDetail(ResourceContext::SCREEN)) !== false;
            }

            $path = $this->pathOf($screen->kind->value, $this->componentOf($screen));
        } catch (Throwable $exception) {
            self::reportOnce($exception);

            return false;
        }

        return $path !== null && in_array(ResourceContext::SCREEN, ScreenChannels::of(StaticConfigHelper::parseYamlFile($path), $path), true);
    }

    /**
     * The app folder that owns the screen, `setup` for the core's.
     */
    public function ownerAppOf(Screen $screen): ?string
    {
        try {
            $component = $this->componentOf($screen);
        } catch (Throwable $exception) {
            self::reportOnce($exception);

            return null;
        }

        return $component === null ? null : ComponentNaming::ownerApp($component);
    }

    /**
     * Whether the signed-in person may open the page of a named route in the selected tenant; the form of a new record needs create.
     */
    public function allowsRoute(string $routeName): bool
    {
        $route = Route::getRoutes()->getByName($routeName);
        $screen = Screen::fromRoute($route);

        if ($screen !== null) {
            return $this->allows($this->rulesOf($screen), NoerdAuth::user(), TenantHelper::currentTenantId())
                && (! $screen->ofResource() || ! str_ends_with($routeName, '.create') || $this->mayCreate($this->resourceOf($screen->resource)));
        }

        foreach ($route?->gatherMiddleware() ?? [] as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if (str_starts_with($middleware, 'noerd.app:') && ! AccessHelper::canUseApp(...explode(',', mb_substr($middleware, mb_strlen('noerd.app:'))))) {
                return false;
            }

            if ($middleware === 'noerd.setup' && ! AccessHelper::isAdmin()) {
                return false;
            }
        }

        return true;
    }

    public function resourceRuleOf(Resource $resource, bool $list): ?ScreenAccess
    {
        $components = $list ? [['list', $resource->listYaml()], ['detail', $resource->detailYaml()]] : [['detail', $resource->detailYaml()], ['list', $resource->listYaml()]];

        foreach ($components as [$viewType, $component]) {
            if ($this->pathOf($viewType, $component) !== null) {
                return $this->ruleOf($viewType, $component);
            }
        }

        return null;
    }

    public function verdict(?ScreenAccess $rule, ?NoerdUser $user, ?int $tenantId): ScreenAccessVerdict
    {
        if ($rule === null) {
            return ScreenAccessVerdict::Missing;
        }

        if ($user === null || $tenantId === null || ! $user->canAccessTenant($tenantId)) {
            return ScreenAccessVerdict::NotMember;
        }

        if ($rule->profile) {
            return ScreenAccessVerdict::Allowed;
        }

        if ($rule->admin && ! $user->isAdmin($tenantId)) {
            return ScreenAccessVerdict::NotAdmin;
        }

        if ($rule->apps === []) {
            return ScreenAccessVerdict::Allowed;
        }

        if (array_intersect($rule->apps, AccessHelper::assignedApps($tenantId)) === []) {
            return ScreenAccessVerdict::AppNotAssigned;
        }

        return AccessHelper::canUseAppAs($user, $tenantId, ...$rule->apps) ? ScreenAccessVerdict::Allowed : ScreenAccessVerdict::AppAccessDenied;
    }

    /**
     * Every rule of a path must allow: a YAML narrows, never widens.
     *
     * @param  list<ScreenAccess|null>  $rules
     */
    public function verdictOfAll(array $rules, ?NoerdUser $user, ?int $tenantId): ScreenAccessVerdict
    {
        foreach ($rules === [] ? [null] : $rules as $rule) {
            $verdict = $this->verdict($rule, $user, $tenantId);

            if (! $verdict->allowed()) {
                return $verdict;
            }
        }

        return ScreenAccessVerdict::Allowed;
    }

    /**
     * @param  list<ScreenAccess|null>  $rules
     */
    public function allows(array $rules, ?NoerdUser $user, ?int $tenantId): bool
    {
        return $this->verdictOfAll($rules, $user, $tenantId)->allowed();
    }

    /**
     * A screen that cannot be read stays closed, its reason is reported once per request.
     */
    private static function reportOnce(Throwable $exception): void
    {
        $reported = &RequestStateService::bucket('noerd.unreadable-screens');

        if (! isset($reported[$exception->getMessage()])) {
            $reported[$exception->getMessage()] = true;
            report($exception);
        }
    }

    private function componentOf(Screen $screen): ?string
    {
        if ($screen->ofResource()) {
            $resource = $this->resourceOf($screen->resource);

            return $resource?->listYaml() ?? $resource?->detailYaml();
        }

        if ($screen->settings !== null) {
            return app(SettingsRegistry::class)->get($screen->settings)->yaml();
        }

        return is_subclass_of((string) $screen->owner, NamesYaml::class) ? app($screen->owner)->yaml() : null;
    }

    private function resourceOf(?string $resourceClass): ?Resource
    {
        if ($resourceClass === null || ! is_subclass_of($resourceClass, Resource::class)) {
            return null;
        }

        $registry = app(ResourceRegistry::class);

        return $registry->get($registry->keyOf($resourceClass));
    }

    private function resourceRule(?string $resourceClass, bool $list): ?ScreenAccess
    {
        $resource = $this->resourceOf($resourceClass);

        return $resource === null ? null : $this->resourceRuleOf($resource, $list);
    }

    private function mayCreate(?Resource $resource): bool
    {
        return $resource !== null && in_array(Operation::Create, $resource->operations(), true) && AccessHelper::canCreateObject($resource->modelClass());
    }
}
