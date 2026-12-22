<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Commands\Concerns\AsksForTenants;
use Noerd\Commands\Concerns\ResolvesNoerdUser;
use Noerd\Data\ChannelCall;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\ChannelCatalogService;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Services\ScreenAccessService;
use Noerd\Settings\ModelSettings;
use Noerd\Settings\SettingsRegistry;
use ReflectionClass;
use Symfony\Component\Console\Helper\TableSeparator;
use Throwable;

/**
 * What each resource offers on the screens, the REST API and MCP, as one table.
 */
final class ChannelsCommand extends Command
{
    use AsksForTenants;
    use ResolvesNoerdUser;

    /** The row order of a block: these first, then the actions by name. */
    private const OPERATIONS = ['page', 'list', 'get', 'create', 'update', 'delete', 'describe', 'options', 'preview', 'history'];

    protected $signature = 'noerd:channels
                            {--channel=* : Only these channels (screen, api, mcp, agent)}
                            {--resource= : Only this resource key}
                            {--app= : Only what an app gives (the apps: of the screens, e.g. SALES)}
                            {--module= : Only what a module ships (its folder or package, e.g. sales)}
                            {--user= : The id, email or username of a person: only what they may}
                            {--tenant= : The tenant — its id or its name}
                            {--outside : List the routes that write outside the resources, by their reason}
                            {--json : Answer as JSON}';

    protected $description = 'Show per resource, custom page and dialog without a resource what the screens, the REST API and MCP offer — for every client, or for one person in a tenant';

    public function handle(ChannelCatalogService $channelCatalogService): int
    {
        if ($this->option('outside')) {
            return $this->outside($channelCatalogService);
        }

        $available = $channelCatalogService->channels();
        $asked = array_values(array_filter((array) $this->option('channel'), 'is_string'));

        if (($unknown = array_diff($asked, $available)) !== []) {
            $this->error('No channel [' . implode(', ', $unknown) . ']: the channels are ' . implode(', ', $available) . '.');

            return self::FAILURE;
        }

        $channels = $asked === [] ? $available : array_values(array_intersect($available, $asked));

        $user = null;

        if (is_string($this->option('user'))) {
            $user = $this->resolveNoerdUser($this->option('user'));

            if ($user === null) {
                $this->error("No user [{$this->option('user')}].");

                return self::FAILURE;
            }
        }

        $tenant = is_string($this->option('tenant')) ? $this->findTenant($this->option('tenant')) : null;

        if ($tenant === null && is_string($this->option('tenant'))) {
            return self::FAILURE;
        }

        $tenantId = $tenant instanceof NoerdTenant ? (int) $tenant->id : $this->defaultTenantOf($user);

        if ($user !== null && ($tenantId === null || ! $user->canAccessTenant($tenantId))) {
            $this->error($tenantId === null ? 'The user works in no tenant.' : "The user does not work in the tenant [{$tenantId}].");

            return self::FAILURE;
        }

        $resource = is_string($this->option('resource')) ? $this->option('resource') : null;
        $calls = $this->narrow($channelCatalogService->calls($user, $tenantId, $channels, $resource));
        $groups = $this->groups($calls, $channels);

        if ($this->option('json')) {
            $this->line((string) json_encode($this->json($groups, $channels), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($user !== null) {
            $this->components->info(sprintf('What %s may do in the tenant [%d].', $user->loginName(), $tenantId));
        } elseif (($yamlTenant = $tenantId ?? ChannelCatalogService::yamlTenant()) !== null) {
            $this->components->info(sprintf('Everything a client may do once permitted, with the YAMLs of the tenant [%d].', $yamlTenant));
        }

        if ($groups === []) {
            $this->components->warn('Nothing.');

            return self::SUCCESS;
        }

        $this->render($groups, $channels);
        $this->footer($groups, $calls, $channels);

        if (! in_array(ResourceContext::MCP, $channelCatalogService->channels(), true) && $asked === []) {
            $this->line('  <fg=gray>MCP is not listed: no module serves it (noerd/mcp-php).</>');
        }

        return self::SUCCESS;
    }

    /**
     * `acme/sales-php`, `sales-php` and `sales` name the same module, `noerd/framework` and `noerd` the core.
     */
    private static function moduleName(string $name): string
    {
        $name = mb_strtolower(mb_trim($name));

        if ($name === 'noerd/framework') {
            return 'noerd';
        }

        $name = str_contains($name, '/') ? mb_substr($name, mb_strrpos($name, '/') + 1) : $name;

        return str_ends_with($name, '-php') ? mb_substr($name, 0, -4) : $name;
    }

    /**
     * The routes that write outside the resources, by reason.
     */
    private function outside(ChannelCatalogService $channelCatalogService): int
    {
        $routes = $channelCatalogService->outsideChannels();

        if ($this->option('json')) {
            $this->line((string) json_encode($routes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($routes === []) {
            $this->components->warn('Nothing.');

            return self::SUCCESS;
        }

        ksort($routes);
        $rows = [];

        foreach ($routes as $reason => $names) {
            if ($rows !== []) {
                $rows[] = new TableSeparator();
            }

            sort($names);

            foreach ($names as $index => $name) {
                $rows[] = [$index === 0 ? "<options=bold>{$reason}</>" : '', $name];
            }
        }

        $this->table(['Outside the channels', 'Route'], $rows, 'box');

        return self::SUCCESS;
    }

    /**
     * @param  list<ChannelCall>  $calls
     * @param  list<string>  $channels
     * @return array<string, array{group: string|null, label: string, rows: array<string, array{kind: string, description: string, calls: array<string, string>}>}>
     */
    private function groups(array $calls, array $channels): array
    {
        $groups = [];

        foreach ($calls as $call) {
            [$sort, $group, $label] = match (true) {
                $call->resource !== null => ['1 ' . $call->resource, $call->resource, $call->resource],
                $call->settings !== null => ['2 ' . $call->settings, 'settings:' . $call->settings, 'Settings · ' . $call->settings],
                $call->custom !== null => ['3 ' . $call->custom, 'custom:' . $call->custom, 'Custom · ' . $call->custom],
                $call->dialog !== null => ['3~' . $call->dialog, 'dialog:' . $call->dialog, 'Dialog · ' . $call->dialog],
                default => ['4 ' . ($module = $this->moduleOf($call->owner) ?? '-'), 'tools:' . $module, $module . ' · tools'],
            };

            $groups[$sort] ??= ['group' => $group, 'label' => $label, 'rows' => []];
            $row = &$groups[$sort]['rows'][$call->name];
            $row ??= ['kind' => $call->kind, 'description' => $call->description, 'calls' => []];
            $row['description'] = $row['description'] !== '' ? $row['description'] : $call->description;
            $row['calls'][$call->channel] = $call->call;
            unset($row);
        }

        ksort($groups);

        foreach ($groups as &$group) {
            uksort($group['rows'], fn(string $a, string $b): int => [$this->rank($a), $a] <=> [$this->rank($b), $b]);
        }

        return $groups;
    }

    private function rank(string $name): int
    {
        $index = array_search($name, self::OPERATIONS, true);

        return $index === false ? count(self::OPERATIONS) : $index;
    }

    /**
     * @param  array<string, array{group: string|null, label: string, rows: array<string, array{kind: string, description: string, calls: array<string, string>}>}>  $groups
     * @param  list<string>  $channels
     */
    private function render(array $groups, array $channels): void
    {
        $verbose = $this->output->isVerbose();
        $headers = ['Resource', '', ...array_map(fn(string $channel): string => $this->title($channel), $channels)];
        $rows = [];

        foreach ($groups as $group) {
            if ($rows !== []) {
                $rows[] = new TableSeparator();
            }

            $first = true;

            foreach ($group['rows'] as $name => $row) {
                $cells = [$first ? "<options=bold>{$group['label']}</>" : '', $name];
                $first = false;

                foreach ($channels as $channel) {
                    $call = $row['calls'][$channel] ?? null;
                    $cells[] = $call === null ? '<fg=gray>–</>' : ($verbose ? $call : '<fg=green>✓</>');
                }

                $rows[] = $cells;
            }
        }

        $this->table($headers, $rows, 'box');
    }

    /**
     * @param  array<string, array{group: string|null, label: string, rows: array<string, mixed>}>  $groups
     * @param  list<ChannelCall>  $calls
     * @param  list<string>  $channels
     */
    private function footer(array $groups, array $calls, array $channels): void
    {
        $resources = count(array_filter($groups, fn(array $group): bool => ! str_contains((string) $group['group'], ':')));
        $parts = [sprintf('%d %s', $resources, $resources === 1 ? 'resource' : 'resources')];

        foreach ($channels as $channel) {
            $parts[] = $this->title($channel) . ' ' . count(array_filter($calls, fn(ChannelCall $call): bool => $call->channel === $channel));
        }

        $this->newLine();
        $this->line('  <fg=gray>' . implode(' · ', $parts) . '</>');
    }

    /**
     * @param  array<string, array{group: string|null, label: string, rows: array<string, array{kind: string, description: string, calls: array<string, string>}>}>  $groups
     * @param  list<string>  $channels
     * @return list<array<string, mixed>>
     */
    private function json(array $groups, array $channels): array
    {
        return array_values(array_map(fn(array $group): array => [
            'group' => $group['group'],
            'label' => $group['label'],
            'rows' => array_map(
                function (string $name, array $row) use ($channels): array {
                    $cells = ['name' => $name, 'kind' => $row['kind'], 'description' => $row['description']];

                    foreach ($channels as $channel) {
                        $cells[$channel] = $row['calls'][$channel] ?? null;
                    }

                    return $cells;
                },
                array_keys($group['rows']),
                $group['rows'],
            ),
        ], $groups));
    }

    /**
     * @param  list<ChannelCall>  $calls
     * @return list<ChannelCall>
     */
    private function narrow(array $calls): array
    {
        $app = is_string($this->option('app')) ? mb_strtoupper(mb_trim($this->option('app'))) : null;
        $module = is_string($this->option('module')) ? self::moduleName($this->option('module')) : null;

        if ($app === null && $module === null) {
            return $calls;
        }

        return array_values(array_filter($calls, function (ChannelCall $call) use ($app, $module): bool {
            [$owner, $apps] = $this->originOf($call);

            return ($app === null || in_array($app, $apps, true)) && ($module === null || $this->moduleOf($owner) === $module);
        }));
    }

    /**
     * The class a call comes from and the apps that give it.
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private function originOf(ChannelCall $call): array
    {
        static $origins = [];
        $key = $call->resource !== null ? 'r:' . $call->resource : ($call->settings !== null ? 's:' . $call->settings : null);

        if ($call->custom !== null && $key === null) {
            return $origins['c:' . $call->custom] ??= [$call->owner, app(ScreenAccessService::class)->ruleOf('custom', app(CustomPageDirectoryService::class)->get($call->custom)->yaml())->apps ?? []];
        }

        if ($key === null) {
            return [$call->owner, array_map('mb_strtoupper', $call->apps)];
        }

        return $origins[$key] ??= (function () use ($call): array {
            $screenAccessService = app(ScreenAccessService::class);

            if ($call->resource !== null) {
                $resource = app(ResourceRegistry::class)->get($call->resource);
                $rules = [$screenAccessService->resourceRuleOf($resource, true), $screenAccessService->resourceRuleOf($resource, false)];

                return [$resource::class, array_values(array_unique(array_merge(...array_map(fn($rule): array => $rule->apps ?? [], $rules))))];
            }

            $settings = app(SettingsRegistry::class)->get((string) $call->settings);
            $owner = $settings instanceof ModelSettings ? $settings->model() : $settings::class;

            return [$owner, $screenAccessService->ruleOf('settings', $settings->yaml())->apps ?? []];
        })();
    }

    /**
     * The module a class ships with; the innermost vendor/ folder counts.
     */
    private function moduleOf(?string $class): ?string
    {
        if ($class === null || ! class_exists($class)) {
            return null;
        }

        try {
            $file = str_replace('\\', '/', (string) (new ReflectionClass($class))->getFileName());
        } catch (Throwable) {
            return null;
        }

        if (preg_match('#.*/(?:app-modules/([^/]+)|vendor/([^/]+/[^/]+))/#', $file, $match) === 1) {
            return self::moduleName($match[2] ?? $match[1]);
        }

        return str_starts_with($class, 'App\\') ? 'app' : null;
    }

    private function title(string $channel): string
    {
        return $channel === 'screen' ? 'Screen' : mb_strtoupper($channel);
    }

    /**
     * The selected tenant while the person may work in it, else their first one.
     */
    private function defaultTenantOf(?NoerdUser $user): ?int
    {
        if ($user === null) {
            return null;
        }

        $selected = (int) $user->selected_tenant_id;

        if ($selected > 0 && $user->canAccessTenant($selected)) {
            return $selected;
        }

        $first = $user->accessibleTenants()->first();

        return $first instanceof NoerdTenant ? (int) $first->getKey() : null;
    }
}
