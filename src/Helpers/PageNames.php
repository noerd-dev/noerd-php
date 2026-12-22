<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Str;
use Noerd\Resources\Resource;

/**
 * The Inertia page of a list or a form is named after the YAML it renders.
 *
 * @internal
 */
final class PageNames
{
    public static function of(string $app, string $yaml): string
    {
        return $app . '/' . Str::studly(ComponentNaming::bareName($yaml));
    }

    public static function ofList(Resource $resource): ?string
    {
        return self::ofComponent($resource->listYaml());
    }

    public static function ofDetail(Resource $resource): ?string
    {
        return self::ofComponent($resource->detailYaml());
    }

    /**
     * The page of a YAML of its own, such as a settings page or a dialog.
     */
    public static function ofYaml(string $component): ?string
    {
        return self::ofComponent($component);
    }

    /**
     * The folder of the page is the namespace of the component, never the folder of its YAML.
     */
    private static function ofComponent(?string $component): ?string
    {
        $namespace = str_contains((string) $component, '::') ? mb_strtolower(Str::before((string) $component, '::')) : '';

        return $namespace === '' ? null : self::of($namespace, (string) $component);
    }
}
