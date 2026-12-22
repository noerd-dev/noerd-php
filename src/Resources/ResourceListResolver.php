<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Validation\ValidationException;
use Noerd\Helpers\StaticConfigHelper;

/**
 * Finds the list YAML a call of a resource uses on its channel.
 */
final class ResourceListResolver
{
    public const DEFAULT_VIEW = 'default';

    /**
     * The list itself, or the first open view where its YAML leaves the channel out.
     *
     * @param  array<string, string>  $views
     */
    public static function defaultView(array $views): string
    {
        return $views === [] || array_key_exists(self::DEFAULT_VIEW, $views) ? self::DEFAULT_VIEW : (string) array_key_first($views);
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public function config(Resource $resource, ResourceContext $context, ?string $view = null): ?array
    {
        if ($context->list !== null) {
            return $context->list;
        }

        $component = $resource->listYaml();
        $view = $view === null || $view === '' ? self::DEFAULT_VIEW : $view;

        if ($component === null) {
            return $view === self::DEFAULT_VIEW ? null : throw $this->unknownView($view);
        }

        $views = $this->views($resource, $context);

        if ($view === self::DEFAULT_VIEW) {
            $view = self::defaultView($views);
        }

        if (! array_key_exists($view, $views)) {
            if ($view !== self::DEFAULT_VIEW) {
                throw $this->unknownView($view);
            }

            return null;
        }

        return StaticConfigHelper::getListConfig($view === self::DEFAULT_VIEW ? $component : "{$component}--{$view}", $resource->modelClass(), $context->channel);
    }

    /**
     * @return array<string, string>
     */
    public function views(Resource $resource, ResourceContext $context): array
    {
        $component = $resource->listYaml();

        if ($component === null) {
            return [];
        }

        return array_map(fn(array $view): string => $view['title'], StaticConfigHelper::getListViews($component, channel: $context->channel));
    }

    private function unknownView(string $view): ValidationException
    {
        return ValidationException::withMessages([
            'view' => __('The list has no view :view.', ['view' => $view]),
        ]);
    }
}
