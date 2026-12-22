<?php

declare(strict_types=1);

namespace Noerd\Presenters;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Noerd\Dashboard\DashboardCardValue;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NavigationSubmenus;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\QuickMenuConfig;
use Noerd\Helpers\ShellState;
use Noerd\Helpers\Tenancy;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdUser;
use Noerd\Services\CountResolverService;
use Noerd\Services\ImpersonationService;
use Noerd\Services\NavigationService;
use Noerd\Services\ScreenAccessService;
use Noerd\Shell\ShellRegistry;

/**
 * The shell around every page of a signed-in person, shared as the `shell` prop.
 *
 * @internal
 */
final class ShellPresenter
{
    public const TENANT_SEARCH_THRESHOLD = 8;

    public function __construct(
        private readonly NavigationService $navigationService,
        private readonly ShellRegistry $registry,
    ) {}

    /**
     * The apps of the selected tenant the person may open.
     *
     * @return list<array{id: int, name: string, title: string, icon: string|null, isActive: bool, url: string}>
     */
    public static function apps(): array
    {
        $apps = [];

        foreach (TenantHelper::getSelectedTenant()->tenantApps ?? [] as $tenantApp) {
            /** @var NoerdApp $tenantApp */
            if ((bool) $tenantApp->pivot->getAttribute('is_hidden') || ! AccessHelper::canAccessApp($tenantApp->name) || ! $tenantApp->isInstalled()) {
                continue;
            }

            $apps[] = [
                'id' => (int) $tenantApp->id,
                'name' => (string) $tenantApp->name,
                'title' => __((string) $tenantApp->title),
                'icon' => $tenantApp->icon,
                'isActive' => (bool) $tenantApp->is_active,
                'url' => route('noerd.apps.open', ['app' => $tenantApp->name], false),
            ];
        }

        return $apps;
    }

    /**
     * An entry whose route is not registered has no target and is hidden by the client.
     *
     * @param  array<string, mixed>  $navi
     * @return array<string, mixed>
     */
    public static function entry(array $navi, Request $request): array
    {
        $link = LinkResolver::fromYaml($navi, in: 'page');
        $create = $link !== null && ! $link['modal'] && isset($navi['route'], $navi['newRoute']) && app(ScreenAccessService::class)->allowsRoute((string) $navi['newRoute'])
            ? LinkResolver::fromYaml(['route' => $navi['newRoute'], 'arguments' => $navi['arguments'] ?? []])
            : null;

        return [
            'key' => (string) ($navi['route'] ?? $navi['url'] ?? $navi['title'] ?? ''),
            'title' => __((string) ($navi['title'] ?? '')),
            'icon' => is_string($navi['icon'] ?? null) ? $navi['icon'] : null,
            'external' => isset($navi['url']) && $link !== null && $link['newTab'],
            'isActive' => NavigationSubmenus::isActiveEntry($navi, $request),
            'link' => $link,
            'create' => $create,
            'count' => $link !== null && isset($navi['count']) ? DashboardCardValue::format(app(CountResolverService::class)->ofShell($navi['count']) ?: null) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Request $request): array
    {
        /** @var NoerdUser $user */
        $user = NoerdAuth::user();
        $blocks = $this->navigationService->blocks();

        return [
            'showSidebar' => ShellState::sidebarVisible(),
            'appBarEnabled' => ShellState::appBarEnabled(),
            'showAppbar' => ShellState::appBarVisible(),
            'navigationWidth' => (string) config('noerd.sidebar.navigation_width', '17.5rem'),
            'appsWidth' => (string) config('noerd.sidebar.apps_width', '5rem'),
            'homeApp' => TenantHelper::HOME_APP,
            'selectedApp' => TenantHelper::getSelectedApp(),
            'apps' => self::apps(),
            'navigation' => $blocks === [] ? null : $this->navigation($blocks, $request),
            'user' => [
                'initials' => (string) $user->initials(),
                'isAdmin' => AccessHelper::isAdmin($user),
                'profileUrl' => Route::has('noerd.profile') ? route('noerd.profile', absolute: false) : null,
                'setupUrl' => AccessHelper::isAdmin($user) && Route::has('noerd.setup') ? route('noerd.setup', absolute: false) : null,
            ],
            'tenants' => Tenancy::showsSwitcher($user) ? $this->tenants($user) : null,
            'quickMenu' => $this->quickMenu(),
            'topBar' => $this->registry->topBarEntries(),
            'banners' => [
                'environment' => $this->environmentBanner(),
                'impersonation' => ImpersonationService::active()
                    ? ['userName' => (string) $user->name, 'stopUrl' => Route::has('noerd.impersonation.stop') ? route('noerd.impersonation.stop', absolute: false) : null]
                    : null,
            ],
            'urls' => [
                'home' => route('noerd.apps', absolute: false),
                'logout' => route('noerd.logout', absolute: false),
                'state' => route('noerd.shell.state', absolute: false),
                'tenant' => route('noerd.tenants.switch', absolute: false),
            ],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $navigation
     * @return array<string, mixed>
     */
    private function navigation(array $navigation, Request $request): array
    {
        $blocks = [];

        foreach ($navigation as $key => $block) {
            if (! is_array($block)) {
                continue;
            }

            $blocks[] = [
                'key' => (string) $key,
                'title' => __((string) ($block['title'] ?? '')),
                'rawTitle' => (string) ($block['title'] ?? ''),
                'icon' => is_string($block['icon'] ?? null) ? $block['icon'] : null,
                'style' => ($block['displayMode'] ?? 'list') === 'buttons' ? 'buttons' : 'list',
                'isSubmenu' => NavigationSubmenus::isSubmenu($block),
                'expanded' => (bool) ($block['show'] ?? false),
                'entries' => array_values(array_map(
                    fn(array $navi): array => self::entry($navi, $request),
                    array_filter((array) ($block['entries'] ?? []), 'is_array'),
                )),
                'entry' => empty($block['entries']) && isset($block['route']) ? self::entry($block, $request) : null,
            ];
        }

        $open = NavigationSubmenus::activeIndex($navigation, $request);

        return ['blocks' => $blocks, 'openSubmenu' => $open === null ? null : (string) $open];
    }

    /**
     * @return array{items: list<array{id: int, name: string}>, selectedId: int|null, currentName: string, showSearch: bool, createUrl: string|null}
     */
    private function tenants(NoerdUser $user): array
    {
        $tenants = $user->accessibleTenants();
        $selected = TenantHelper::getSelectedTenantId();

        return [
            'items' => $tenants->map(fn($tenant): array => ['id' => (int) $tenant->id, 'name' => (string) $tenant->name])->values()->all(),
            'selectedId' => $selected,
            'currentName' => (string) ($tenants->firstWhere('id', $selected)->name ?? __('Tenant')),
            'showSearch' => $tenants->count() >= self::TENANT_SEARCH_THRESHOLD,
            'createUrl' => Tenancy::mayCreateTenant($user) ? app(ShellRegistry::class)->tenantCreationUrl($user) : null,
        ];
    }

    /**
     * @return list<array{key: string, props: array<string, mixed>}>
     */
    private function quickMenu(): array
    {
        $buttons = [];

        foreach (QuickMenuConfig::buttons() as $button) {
            $key = $button['key'] ?? null;

            if (! is_string($key) || ! $this->registry->hasQuickMenu($key)) {
                continue;
            }

            $apps = array_map('strval', (array) ($button['apps'] ?? []));

            if ((isset($button['policy']) && ! AccessHelper::canPassGate((string) $button['policy']))
                || ($apps !== [] && ! AccessHelper::canUseApp(...$apps))) {
                continue;
            }

            $props = $this->registry->quickMenuProps($key);

            if ($props !== null) {
                $buttons[] = ['key' => $key, 'props' => $props];
            }
        }

        return $buttons;
    }

    /**
     * @return array{environment: string, label: string}|null
     */
    private function environmentBanner(): ?array
    {
        $label = match (app()->environment()) {
            'local' => __('Local'),
            'development' => __('Development'),
            'staging' => __('Staging'),
            default => null,
        };

        return $label === null ? null : ['environment' => app()->environment(), 'label' => $label];
    }
}
