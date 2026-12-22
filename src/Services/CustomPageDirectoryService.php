<?php

declare(strict_types=1);

namespace Noerd\Services;

use InvalidArgumentException;
use Noerd\CustomPages\CustomPage;
use Noerd\Resources\Definition\ResourceDirectory;

/**
 * Every custom class of the installation by its key; two classes of one key stop the boot.
 */
final class CustomPageDirectoryService
{
    /** @var array{key: string, customs: array<string, class-string<CustomPage>>}|null */
    private ?array $classes = null;

    /**
     * @return array<string, class-string<CustomPage>>
     */
    public function all(): array
    {
        $directory = app(ResourceDirectory::class);
        $key = implode('|', $directory->namespaces());

        if ($this->classes !== null && $this->classes['key'] === $key) {
            return $this->classes['customs'];
        }

        $customs = [];

        foreach ($directory->siblingClasses('CustomPages', CustomPage::class) as $class) {
            $customKey = $class::key();

            if (isset($customs[$customKey])) {
                throw new InvalidArgumentException(sprintf('The custom pages %s and %s share the key [%s]: rename one of the classes.', $customs[$customKey], $class, $customKey));
            }

            $customs[$customKey] = $class;
        }

        $this->classes = ['key' => $key, 'customs' => $customs];

        return $customs;
    }

    /**
     * @throws InvalidArgumentException  for a key no class has
     */
    public function get(string $key): CustomPage
    {
        $class = $this->all()[$key] ?? throw new InvalidArgumentException("There is no custom page [{$key}].");

        return app($class);
    }

    public function forget(): void
    {
        $this->classes = null;
    }
}
