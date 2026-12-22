<?php

declare(strict_types=1);

namespace Noerd\Services;

/**
 * The host's boost.json; entries are only ever added, never removed.
 *
 * @internal
 */
final class BoostConfigService
{
    private static bool $refreshedInProcess = false;

    public function __construct(private readonly string $path) {}

    public static function forProject(): self
    {
        return new self(base_path('boost.json'));
    }

    /**
     * Whether boost:update already ran in this process, so chained commands render once.
     */
    public static function wasRefreshedInProcess(): bool
    {
        return self::$refreshedInProcess;
    }

    public static function markRefreshedInProcess(bool $refreshed = true): void
    {
        self::$refreshedInProcess = $refreshed;
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /**
     * Boost refuses anything but a JSON object.
     */
    public function isValid(): bool
    {
        return $this->exists() && $this->read() !== null;
    }

    /**
     * Add the missing packages and skills and return what was added.
     *
     * @param  string[]  $packages
     * @param  string[]  $skills
     * @return array{packages: string[], skills: string[]}
     */
    public function ensure(array $packages, array $skills): array
    {
        $added = ['packages' => [], 'skills' => []];

        $config = $this->read();
        if ($config === null) {
            return $added;
        }

        foreach (['packages' => $packages, 'skills' => $skills] as $key => $wanted) {
            $current = $this->stringList($key, $config);

            foreach ($wanted as $name) {
                if (! in_array($name, $current, true)) {
                    $current[] = $name;
                    $added[$key][] = $name;
                }
            }

            if ($added[$key] !== []) {
                $config[$key] = array_values($current);
            }
        }

        if ($added['packages'] !== [] || $added['skills'] !== []) {
            $this->write($config);
        }

        return $added;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(): ?array
    {
        if (! $this->exists()) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($this->path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return string[]
     */
    private function stringList(string $key, array $config): array
    {
        $value = $config[$key] ?? [];

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function write(array $config): void
    {
        file_put_contents(
            $this->path,
            json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
        );
    }
}
