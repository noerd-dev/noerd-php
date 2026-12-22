<?php

declare(strict_types=1);

namespace Noerd\Data;

use Symfony\Component\Yaml\Yaml;

/**
 * The keys of a form theme's theme.yml that change what a form carries.
 *
 * @internal
 */
final class ThemeDefinition
{
    public function __construct(
        public string $name,
        public ?string $label = null,
        /** A rendering mode of the core, never an installation's theme. */
        public bool $hidden = false,
        public bool $textOnly = false,
        public bool $fullWidthRows = false,
        public bool $numbersRows = false,
        public ?string $gridClasses = null,
        public ?string $buttonClasses = null,
    ) {}

    public static function fromYamlFile(string $name, string $path): self
    {
        $data = Yaml::parseFile($path);

        return self::fromArray($name, is_array($data) ? $data : []);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(string $name, array $data): self
    {
        return new self(
            name: $name,
            label: is_string($data['label'] ?? null) ? $data['label'] : null,
            hidden: (bool) ($data['hidden'] ?? false),
            textOnly: (bool) ($data['textOnly'] ?? false),
            fullWidthRows: (bool) ($data['fullWidthRows'] ?? false),
            numbersRows: (bool) ($data['numbersRows'] ?? false),
            gridClasses: is_string($data['gridClasses'] ?? null) ? $data['gridClasses'] : null,
            buttonClasses: is_string($data['buttonClasses'] ?? null) ? $data['buttonClasses'] : null,
        );
    }

    /**
     * What the frontend needs to draw a form in this theme.
     *
     * @return array{name: string, gridClasses: string|null, buttonClasses: string|null}
     */
    public function toFrontend(): array
    {
        return [
            'name' => $this->name,
            'gridClasses' => $this->gridClasses,
            'buttonClasses' => $this->buttonClasses,
        ];
    }
}
