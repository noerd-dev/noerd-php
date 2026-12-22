<?php

declare(strict_types=1);

namespace Noerd\Dashboard;

use Noerd\Presenters\LinkResolver;
use Noerd\Services\ScreenAccessService;

final class DashboardSection
{
    private ?string $text = null;

    /** @var list<array<string, mixed>> */
    private array $actions = [];

    /**
     * @param  list<DashboardCard>  $cards
     */
    private function __construct(
        private readonly string $title,
        private readonly array $cards,
    ) {}

    /**
     * @param  list<DashboardCard>  $cards
     */
    public static function make(string $title, array $cards): self
    {
        return new self($title, $cards);
    }

    /**
     * The section of a dashboard YAML.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromYaml(array $config): self
    {
        $entries = static fn(string $key): array => array_values(array_filter((array) ($config[$key] ?? []), is_array(...)));

        $section = new self((string) ($config['title'] ?? ''), array_map(DashboardCard::fromYaml(...), $entries('cards')));
        $section->text = is_string($config['text'] ?? null) && $config['text'] !== '' ? $config['text'] : null;
        $section->actions = $entries('actions');

        return $section;
    }

    /**
     * @return array{title: string, text: string|null, actions: list<array{label: string, icon: string|null, style: string, link: array{url: string, modal: bool, newTab: bool}}>, cards: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'title' => __($this->title),
            'text' => $this->text === null ? null : __($this->text),
            'actions' => array_values(array_filter(array_map(self::action(...), $this->actions))),
            'cards' => array_values(array_filter(array_map(
                fn(DashboardCard $card): ?array => $card->toArray(),
                $this->cards,
            ))),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{label: string, icon: string|null, style: string, link: array{url: string, modal: bool, newTab: bool}}|null
     */
    private static function action(array $config): ?array
    {
        if (is_string($config['route'] ?? null) && ! app(ScreenAccessService::class)->allowsRoute($config['route'])) {
            return null;
        }

        $link = LinkResolver::fromYaml($config);

        return $link === null ? null : [
            'label' => __((string) ($config['label'] ?? '')),
            'icon' => is_string($config['icon'] ?? null) ? $config['icon'] : null,
            'style' => ($config['style'] ?? null) === 'secondary' ? 'secondary' : 'primary',
            'link' => $link,
        ];
    }
}
