<?php

declare(strict_types=1);

namespace Noerd\Shell;

use Closure;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdUser;
use Throwable;

/**
 * What modules add to the shell: a key the client maps to its own component, and the data it shows.
 */
final class ShellRegistry
{
    /** @var array<string, array{props: Closure(): (array<string, mixed>|null), apps: list<string>}> */
    private array $quickMenu = [];

    /** @var array<string, array{props: Closure(): (array<string, mixed>|null), apps: list<string>, sort: int}> */
    private array $topBar = [];

    /** @var array<string, array{props: Closure(): (array<string, mixed>|null), sort: int}> */
    private array $login = [];

    /** @var array<string, array{tool: Closure(HeaderToolContext): (array<string, mixed>|null), sort: int}> */
    private array $headerTools = [];

    /** @var (Closure(NoerdUser): ?string)|null */
    private ?Closure $tenantCreation = null;

    /**
     * An entry of the quick menu; `$props` answers null when it has nothing to show.
     *
     * @param  Closure(): (array<string, mixed>|null)  $props
     * @param  list<string>  $apps
     */
    public function quickMenu(string $key, Closure $props, array $apps = []): void
    {
        $this->quickMenu[$key] = ['props' => $props, 'apps' => $apps];
    }

    public function hasQuickMenu(string $key): bool
    {
        return isset($this->quickMenu[$key]);
    }

    /**
     * The data of one quick menu entry; a failing entry never breaks the page.
     *
     * @return array<string, mixed>|null
     */
    public function quickMenuProps(string $key): ?array
    {
        $entry = $this->quickMenu[$key] ?? null;

        if ($entry === null || ($entry['apps'] !== [] && ! AccessHelper::canUseApp(...$entry['apps']))) {
            return null;
        }

        try {
            return ($entry['props'])();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * An entry of the top bar, shown without a YAML line while its module is installed.
     *
     * @param  Closure(): (array<string, mixed>|null)  $props
     * @param  list<string>  $apps
     */
    public function topBar(string $key, Closure $props, array $apps = [], int $sort = 100): void
    {
        $this->topBar[$key] = ['props' => $props, 'apps' => $apps, 'sort' => $sort];
    }

    /**
     * The top bar entries of this request; a failing entry is left out, never the page.
     *
     * @return list<array{key: string, props: array<string, mixed>}>
     */
    public function topBarEntries(): array
    {
        $entries = $this->topBar;
        uasort($entries, fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);
        $shown = [];

        foreach ($entries as $key => $entry) {
            if ($entry['apps'] !== [] && ! AccessHelper::canUseApp(...$entry['apps'])) {
                continue;
            }

            try {
                $props = ($entry['props'])();
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if ($props !== null) {
                $shown[] = ['key' => (string) $key, 'props' => $props];
            }
        }

        return $shown;
    }

    /**
     * An entry of the login page above the password form, such as a single sign-on button.
     *
     * @param  Closure(): (array<string, mixed>|null)  $props
     */
    public function login(string $key, Closure $props, int $sort = 100): void
    {
        $this->login[$key] = ['props' => $props, 'sort' => $sort];
    }

    /**
     * The login page entries; a failing entry is left out, never the login.
     *
     * @return list<array{key: string, props: array<string, mixed>}>
     */
    public function loginEntries(): array
    {
        $entries = $this->login;
        uasort($entries, fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);
        $shown = [];

        foreach ($entries as $key => $entry) {
            try {
                $props = ($entry['props'])();
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if ($props !== null) {
                $shown[] = ['key' => (string) $key, 'props' => $props];
            }
        }

        return $shown;
    }

    /**
     * An icon button in the header of every resource list and form; `download: true` saves the file its URL answers.
     * With `props` instead of a URL the client draws the component registered under the key.
     *
     * @param  Closure(HeaderToolContext): (array<string, mixed>|null)  $tool
     */
    public function headerTool(string $key, Closure $tool, int $sort = 100): void
    {
        $this->headerTools[$key] = ['tool' => $tool, 'sort' => $sort];
    }

    /**
     * The header tools of one list or form; a failing tool is left out, never the page.
     *
     * @return list<array{key: string, label: string, icon: string|null, link: array{url: string, modal: bool, newTab: bool}, download: bool}|array{key: string, props: array<string, mixed>}>
     */
    public function headerTools(HeaderToolContext $context): array
    {
        $tools = $this->headerTools;
        uasort($tools, fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);
        $shown = [];

        foreach ($tools as $key => $entry) {
            try {
                $tool = ($entry['tool'])($context);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if (is_array($tool['props'] ?? null)) {
                $shown[] = ['key' => (string) $key, 'props' => $tool['props']];

                continue;
            }

            if (! is_array($tool) || ! is_string($tool['url'] ?? null) || $tool['url'] === '') {
                continue;
            }

            $shown[] = [
                'key' => (string) $key,
                'label' => (string) ($tool['label'] ?? ''),
                'icon' => is_string($tool['icon'] ?? null) ? $tool['icon'] : null,
                'link' => ['url' => $tool['url'], 'modal' => (bool) ($tool['modal'] ?? true), 'newTab' => false],
                'download' => (bool) ($tool['download'] ?? false),
            ];
        }

        return $shown;
    }

    /**
     * The "New tenant" entry of the tenant switcher; the core has no such page of its own.
     *
     * @param  Closure(NoerdUser): ?string  $url
     */
    public function tenantCreation(Closure $url): void
    {
        $this->tenantCreation = $url;
    }

    public function hasTenantCreation(): bool
    {
        return $this->tenantCreation instanceof Closure;
    }

    public function tenantCreationUrl(NoerdUser $user): ?string
    {
        if (! $this->tenantCreation instanceof Closure) {
            return null;
        }

        try {
            $url = ($this->tenantCreation)($user);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }
}
