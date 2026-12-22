<?php

declare(strict_types=1);

namespace Noerd\Testing;

use Illuminate\Support\ServiceProvider;
use Noerd\Helpers\StaticConfigHelper;
use ReflectionClass;

/**
 * The test case of a module with a standalone Testbench suite: the core plus the module's providers.
 */
abstract class ModuleTestCase extends TestCase
{
    /** @var list<class-string<ServiceProvider>> */
    protected array $moduleProviders = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->moduleRoots() as $root) {
            $this->linkModuleIntoSkeleton($root);
        }
    }

    /**
     * StaticConfigHelper's module mapping is a process-global static; a later host suite would read the skeleton's.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            StaticConfigHelper::clearModuleSourceCache();
        }
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ...$this->moduleProviders()];
    }

    /**
     * @return list<class-string<ServiceProvider>>
     */
    protected function moduleProviders(): array
    {
        return $this->moduleProviders;
    }

    /**
     * The roots of the listed modules, derived from {root}/src/Providers/.
     *
     * @return list<string>
     */
    protected function moduleRoots(): array
    {
        $roots = [];

        foreach ($this->moduleProviders() as $provider) {
            $file = (new ReflectionClass($provider))->getFileName();
            if ($file === false) {
                continue;
            }

            $root = dirname($file, 3);
            if (is_file($root . '/composer.json')) {
                $roots[] = realpath($root) ?: $root;
            }
        }

        return array_values(array_unique($roots));
    }
}
