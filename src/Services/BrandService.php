<?php

declare(strict_types=1);

namespace Noerd\Services;

final class BrandService
{
    /**
     * @return array<string, string>
     */
    public function colors(): array
    {
        $brand = config('noerd.appearance.brand.active', 'default');
        $presets = config("noerd.appearance.brand.presets.{$brand}", config('noerd.appearance.brand.presets.default', []));
        $overrides = config('noerd.appearance.brand.overrides', []);

        $resolved = [];
        foreach ($presets as $key => $value) {
            $override = $overrides[$key] ?? null;
            $resolved[$key] = $override ?: $value;
        }

        return $resolved;
    }

    public function color(string $key): ?string
    {
        return $this->colors()[$key] ?? null;
    }

    /**
     * Get CSS custom property overrides as an inline style string.
     */
    public function cssCustomProperties(): string
    {
        $colors = $this->colors();
        $parts = [];
        foreach ($colors as $key => $value) {
            $parts[] = "--color-{$key}: {$value};";
        }

        return implode(' ', $parts);
    }

    /**
     * The brand stylesheet; the checkbox mark is written in because a data-URI SVG cannot read a custom property.
     */
    public function stylesheet(): string
    {
        $properties = $this->cssCustomProperties();
        $checkColor = $this->color('brand-primary-text');

        if ($checkColor !== null) {
            $properties = mb_trim($properties . ' --noerd-checkbox-check: ' . $this->checkMark($checkColor) . ';');
        }

        return ":root { {$properties} }\n";
    }

    /**
     * The cache-busting version of the stylesheet URL.
     */
    public function stylesheetVersion(): string
    {
        return mb_substr(md5($this->stylesheet()), 0, 12);
    }

    private function checkMark(string $color): string
    {
        $fill = str_replace('#', '%23', $color);

        return "url(\"data:image/svg+xml,%3csvg viewBox='0 0 16 16' fill='{$fill}' xmlns='http://www.w3.org/2000/svg'%3e"
            . "%3cpath d='M12.207 4.793a1 1 0 010 1.414l-5 5a1 1 0 01-1.414 0l-2-2a1 1 0 011.414-1.414L6.5 9.086l4.293-4.293a1 1 0 011.414 0z'/%3e%3c/svg%3e\")";
    }
}
