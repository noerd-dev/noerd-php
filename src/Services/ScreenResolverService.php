<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Noerd\Contracts\TenantSingletonContract;
use Noerd\CustomPages\CustomPage;
use Noerd\Dashboard\Dashboard;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;
use Noerd\Helpers\PageNames;
use Noerd\Http\Controllers\DialogController;
use Noerd\Resources\Dialog;
use Noerd\Resources\Resource;
use Noerd\Settings\ModelSettings;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsRegistry;

/**
 * The screens `Route::noerd()` registers for a class: the list and the form of a resource, else its one page.
 *
 * @internal
 */
final class ScreenResolverService
{
    public function __construct(private readonly SettingsRegistry $settingsRegistry) {}

    /**
     * @return list<Screen>
     *
     * @throws InvalidArgumentException
     */
    public function ofClass(string $class): array
    {
        $class = mb_ltrim($class, '\\');

        if (is_subclass_of($class, Resource::class)) {
            $resource = app($class);
            $list = PageNames::ofList($resource);
            $detail = PageNames::ofDetail($resource);

            return array_values(array_filter([
                $list === null ? null : new Screen(ScreenKind::List, $list, $class, $class),
                $detail === null ? null : new Screen(ScreenKind::Detail, $detail, $class, $class),
            ])) ?: throw new InvalidArgumentException("The resource {$class} names neither a list nor a detail YAML.");
        }

        if (is_subclass_of($class, Dialog::class)) {
            $dialog = app($class);

            if (! $dialog->standsAlone()) {
                throw new InvalidArgumentException("The dialog {$class} belongs to the resource {$dialog->resource()}, whose routes serve it: Route::noerd() takes only a dialog without a resource.");
            }

            return [new Screen(ScreenKind::Dialog, DialogController::PAGE, $class)];
        }

        [$kind, $settings] = match (true) {
            is_subclass_of($class, Settings::class), is_subclass_of($class, TenantSingletonContract::class) => [ScreenKind::Settings, $this->settingsKey($class)],
            is_subclass_of($class, Dashboard::class) => [ScreenKind::Dashboard, null],
            is_subclass_of($class, CustomPage::class) => [ScreenKind::Custom, null],
            default => throw new InvalidArgumentException("Route::noerd() takes the class of a resource, settings (or the tenant singleton they store), dashboard, custom page or dialog without a resource; [{$class}] is none."),
        };

        $yaml = $settings === null ? app($class)->yaml() : (string) $this->settingsRegistry->get($settings)->yaml();
        $page = PageNames::ofYaml($yaml) ?? throw new InvalidArgumentException("The YAML of {$class} names no app.");

        return [new Screen($kind, $page, $class, settings: $settings)];
    }

    /**
     * @throws InvalidArgumentException
     */
    private function settingsKey(string $class): string
    {
        $key = $this->settingsRegistry->keyOf($class);

        if ($key !== null) {
            return $key;
        }

        $yaml = (is_subclass_of($class, Settings::class) ? app($class) : new ModelSettings($class))->yaml()
            ?? throw new InvalidArgumentException("The settings {$class} have no YAML: add app-configs/{app}/settings/" . Str::kebab(class_basename($class)) . '.yml.');

        return $this->settingsRegistry->add($class, $yaml);
    }
}
