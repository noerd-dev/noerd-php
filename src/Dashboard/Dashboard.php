<?php

declare(strict_types=1);

namespace Noerd\Dashboard;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;
use Noerd\Contracts\NamesYaml;
use Noerd\Helpers\ModalPosition;
use Noerd\Helpers\PackageYaml;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Services\ScreenAccessService;

/**
 * The start page of an app: its YAML holds title, access and cards; a card that needs PHP stands in sections().
 */
abstract class Dashboard implements NamesYaml
{
    protected ?string $yaml = null;

    /**
     * The cards the YAML cannot state, below the ones of the section with the same title.
     *
     * @return list<DashboardSection>
     */
    public function sections(Request $request): array
    {
        return [];
    }

    /**
     * @return list<array{title: string, text: string|null, actions: list<array<string, mixed>>, cards: list<array<string, mixed>>}>
     */
    final public function present(Request $request): array
    {
        $sections = [];

        foreach ([...$this->yamlSections(), ...$this->sections($request)] as $section) {
            $section = $section->toArray();
            $known = $sections[$section['title']] ?? null;

            $sections[$section['title']] = $known === null ? $section : [
                ...$known,
                'text' => $known['text'] ?? $section['text'],
                'actions' => [...$known['actions'], ...$section['actions']],
                'cards' => [...$known['cards'], ...$section['cards']],
            ];
        }

        return array_values(array_filter($sections, fn(array $section): bool => $section['text'] !== null || $section['actions'] !== [] || $section['cards'] !== []));
    }

    /**
     * @return array<string, mixed>
     */
    public function props(Request $request): array
    {
        return [];
    }

    /**
     * The YAML of the dashboard, by default named after the class.
     *
     * @throws LogicException
     */
    final public function yaml(): string
    {
        if ($this->yaml !== null) {
            return $this->yaml;
        }

        $name = Str::kebab(class_basename(static::class));

        return PackageYaml::component(static::class, 'dashboards', $name) ?? throw new LogicException(sprintf(
            'The dashboard %s has no YAML: add app-configs/{app}/dashboards/%s.yml to %s.',
            static::class,
            $name,
            PackageYaml::packageRoot(static::class) ?? 'its package',
        ));
    }

    public function title(): string
    {
        return (string) ($this->config()['title'] ?? '');
    }

    final public function modalPosition(): string
    {
        return ModalPosition::of($this->config());
    }

    /**
     * @return list<DashboardSection>
     */
    private function yamlSections(): array
    {
        $sections = $this->config()['sections'] ?? [];

        return array_values(array_map(
            DashboardSection::fromYaml(...),
            array_filter(is_array($sections) ? $sections : [], is_array(...)),
        ));
    }

    /**
     * @return array<mixed>
     */
    private function config(): array
    {
        $path = app(ScreenAccessService::class)->pathOf('dashboard', $this->yaml());

        return $path === null ? [] : StaticConfigHelper::parseYamlFile($path);
    }
}
