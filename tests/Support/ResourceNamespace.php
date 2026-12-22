<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ModelResource;

/**
 * Throwaway resource classes in a namespace of their own, loaded like those of a package.
 */
final class ResourceNamespace
{
    private static int $count = 0;

    /** @var array<string, ClassLoader> */
    private static array $loaders = [];

    /**
     * @param  array<string, array{model?: class-string, extends?: class-string, contract?: array<string, mixed>, list?: string|null, layout?: string|null}>  $resources  class name => what it declares
     * @return string the namespace
     */
    public static function of(array $resources): string
    {
        $namespace = 'ZzResources' . getmypid() . 'N' . ++self::$count . '\\Resources';
        $root = self::root() . '/' . str_replace('\\', '/', $namespace);
        File::ensureDirectoryExists($root);

        foreach ($resources as $name => $resource) {
            $body = '';

            if (isset($resource['model'])) {
                $body .= "    public static function model(): string\n    {\n        return \\{$resource['model']}::class;\n    }\n";
            }
            if (array_key_exists('contract', $resource)) {
                $body .= "    public static function contract(): array\n    {\n        return " . var_export($resource['contract'], true) . ";\n    }\n";
            }
            foreach (['list' => 'listYaml', 'layout' => 'detailYaml'] as $key => $property) {
                if (array_key_exists($key, $resource)) {
                    $body .= "    protected string|false|null \${$property} = " . var_export($resource[$key] ?? false, true) . ";\n";
                }
            }

            $extends = $resource['extends'] ?? ModelResource::class;
            File::put("{$root}/{$name}.php", "<?php\n\nnamespace {$namespace};\n\nclass {$name} extends \\{$extends}\n{\n{$body}}\n");
        }

        self::load($namespace . '\\', $root);

        return $namespace;
    }

    /**
     * A directory of the resources of these classes alone.
     *
     * @param  array<string, array<string, mixed>>  $resources
     */
    public static function directory(array $resources): ResourceDirectory
    {
        $directory = new ResourceDirectory();
        $directory->addNamespace(self::of($resources));

        return $directory;
    }

    public static function root(): string
    {
        static $root = null;

        if ($root === null) {
            $root = sys_get_temp_dir() . '/zz-resource-namespaces-' . getmypid();
            register_shutdown_function(fn() => (new Filesystem())->deleteDirectory($root));
        }

        return $root;
    }

    public static function load(string $prefix, string $path): void
    {
        self::forget($prefix);

        $loader = new ClassLoader('/zz-vendor/' . md5($prefix));
        $loader->addPsr4($prefix, $path);
        $loader->register();
        self::$loaders[$prefix] = $loader;
    }

    public static function forget(string $prefix): void
    {
        if (isset(self::$loaders[$prefix])) {
            self::$loaders[$prefix]->unregister();
            unset(self::$loaders[$prefix]);
        }
    }
}
