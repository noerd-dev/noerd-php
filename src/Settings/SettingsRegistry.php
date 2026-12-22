<?php

declare(strict_types=1);

namespace Noerd\Settings;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Noerd\Contracts\TenantSingletonContract;
use Noerd\Data\Screen;

/**
 * The settings of the installation by key.
 */
final class SettingsRegistry
{
    /** @var array<string, class-string<Settings>|class-string<Model>> */
    private array $settings = [];

    /** @var array<string, Settings> */
    private array $instances = [];

    private bool $routesRead = false;

    /**
     * Settings that only store their fields need no class: the tenant singleton alone.
     *
     * @param  class-string<Settings>|class-string<Model>  $settings
     */
    public function register(string $key, string $settings): void
    {
        if (! is_a($settings, Settings::class, true) && ! is_subclass_of($settings, TenantSingletonContract::class)) {
            throw new InvalidArgumentException("The settings [{$key}] name [{$settings}], which is neither a Settings class nor a tenant singleton.");
        }

        $this->settings[$key] = $settings;
        unset($this->instances[$key]);
    }

    /**
     * The key of settings a `Route::noerd()` line names without a registration: their app, else their YAML.
     *
     * @param  class-string<Settings>|class-string<Model>  $class
     */
    public function add(string $class, string $yaml): string
    {
        $app = Str::before($yaml, '::');
        $key = isset($this->settings[$app]) ? Str::after($yaml, '::') : $app;
        $this->register($key, $class);

        return $key;
    }

    public function has(string $key): bool
    {
        $this->readRoutes();

        return isset($this->settings[$key]);
    }

    public function get(string $key): Settings
    {
        $this->readRoutes();

        if (! isset($this->settings[$key])) {
            throw new InvalidArgumentException("There are no settings [{$key}].");
        }

        return $this->instances[$key] ??= is_a($this->settings[$key], Settings::class, true)
            ? app($this->settings[$key])
            : new ModelSettings($this->settings[$key]);
    }

    /**
     * @return class-string<Settings>|null
     */
    public function classOf(string $key): ?string
    {
        $this->readRoutes();

        $class = $this->settings[$key] ?? null;

        return $class !== null && is_a($class, Settings::class, true) ? $class : null;
    }

    /**
     * The key a settings class, or the model of settings without one, is registered under.
     *
     * @param  class-string<Settings>|class-string<Model>  $class
     */
    public function keyOf(string $class): ?string
    {
        $this->readRoutes();

        $key = array_search(mb_ltrim($class, '\\'), $this->settings, true);

        return $key === false ? null : (string) $key;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        $this->readRoutes();

        return array_keys($this->settings);
    }

    /**
     * @return list<string>
     */
    public function openFor(string $channel): array
    {
        return array_values(array_filter($this->keys(), fn(string $key): bool => $this->get($key)->opensChannel($channel)));
    }

    /**
     * Cached routes register nothing, so their settings are read off their metadata.
     */
    private function readRoutes(): void
    {
        if ($this->routesRead || ! app()->routesAreCached() || ! app()->isBooted()) {
            return;
        }

        $this->routesRead = true;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $screen = Screen::fromRoute($route);

            if ($screen?->settings !== null && $screen->owner !== null && ! isset($this->settings[$screen->settings])) {
                $this->register($screen->settings, $screen->owner);
            }
        }
    }
}
