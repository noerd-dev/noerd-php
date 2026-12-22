<?php

declare(strict_types=1);

namespace Noerd\Data;

use Illuminate\Routing\Route;
use Noerd\Enums\ScreenKind;

/**
 * The page a `Route::noerd()` route shows and its class; stored as strings in the route metadata so route:cache keeps it.
 */
final readonly class Screen
{
    public const METADATA = 'noerdScreen';

    public function __construct(
        public ScreenKind $kind,
        public string $page,
        public ?string $owner = null,
        public ?string $resource = null,
        public ?string $settings = null,
        public ?string $base = null,
    ) {}

    public static function fromRoute(mixed $route): ?self
    {
        $data = $route instanceof Route ? $route->getMetadata(self::METADATA) : null;
        $kind = is_array($data) ? ScreenKind::tryFrom((string) ($data['kind'] ?? '')) : null;

        if ($kind === null || ! is_string($data['page'] ?? null)) {
            return null;
        }

        return new self(
            $kind,
            $data['page'],
            self::stringOrNull($data['owner'] ?? null),
            self::stringOrNull($data['resource'] ?? null),
            self::stringOrNull($data['settings'] ?? null),
            self::stringOrNull($data['base'] ?? null),
        );
    }

    public function ofResource(): bool
    {
        return $this->resource !== null && in_array($this->kind, [ScreenKind::List, ScreenKind::Detail], true);
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function toMetadata(string $base): array
    {
        return [self::METADATA => array_filter([
            'kind' => $this->kind->value,
            'page' => $this->page,
            'owner' => $this->owner,
            'resource' => $this->resource,
            'settings' => $this->settings,
            'base' => $base,
        ], fn(?string $value): bool => $value !== null)];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
