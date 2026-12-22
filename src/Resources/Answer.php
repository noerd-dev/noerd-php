<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Model;
use NoDiscard;

/**
 * What a step told with `answer()` and `then()`, on every channel. Never stored.
 */
final readonly class Answer
{
    /**
     * @param  string|null  $message  the text, or the translation key `$counts` fill in
     * @param  Model|null  $record  the record the screen goes on to
     * @param  array<string, mixed>  $data  facts for a machine client
     * @param  array<string, int>  $counts  summed up over the records of a bulk run; the first is `:count`
     * @param  list<array{label: string, value: string, secret?: bool}>  $lines  shown once on the screen
     * @param  Model|null  $subject  the record the step ran on
     * @param  Download|null  $file  the file the step made
     * @param  array{name: string, mime: string, size: int, url: string, expires_at: string}|null  $download  the kept file
     * @param  array{resource: string|null, dialog: string, id: int|string|null, arguments: array<string, mixed>}|null  $then
     */
    public function __construct(
        public ?string $message = null,
        public ?Model $record = null,
        public array $data = [],
        public array $counts = [],
        public array $lines = [],
        public ?string $url = null,
        public ?Model $subject = null,
        public ?DialogCall $next = null,
        public ?array $then = null,
        public ?Download $file = null,
        public ?array $download = null,
    ) {}

    /**
     * What a screen says after the step ran once or for several records.
     *
     * @param  list<self>  $answers
     */
    public static function textOf(array $answers): ?string
    {
        $messages = array_values(array_unique(array_filter(array_map(fn(self $answer): ?string => $answer->message, $answers))));

        if ($messages === []) {
            return null;
        }

        if (count($messages) > 1) {
            return __('Done for :count records.', ['count' => count($answers)]);
        }

        $counts = [];

        foreach ($answers as $answer) {
            foreach ($answer->counts as $name => $count) {
                $counts[$name] = ($counts[$name] ?? 0) + $count;
            }
        }

        $text = __($messages[0]);

        if ($counts === [] || ! is_string($text)) {
            return is_string($text) ? $text : $messages[0];
        }

        $count = $counts['count'] ?? reset($counts);

        return str_contains($text, '|') ? trans_choice($text, $count, $counts) : __($text, ['count' => $count, ...$counts]);
    }

    /**
     * The links to the files the answers carry.
     *
     * @param  list<self>  $answers
     * @return list<string>
     */
    public static function downloadsOf(array $answers): array
    {
        return array_values(array_filter(array_map(fn(self $answer): ?string => $answer->download['url'] ?? null, $answers)));
    }

    public function text(): ?string
    {
        return self::textOf([$this]);
    }

    /**
     * Whether the step said nothing, so the record it ran on is the answer.
     */
    public function isSilent(): bool
    {
        return $this->message === null && $this->record === null && $this->data === [] && $this->counts === [] && $this->lines === [] && $this->url === null && $this->next === null && $this->file === null;
    }

    /**
     * @param  array{resource: string|null, dialog: string, id: int|string|null, arguments: array<string, mixed>}|null  $then
     */
    #[NoDiscard]
    public function with(?string $url, ?array $then): self
    {
        return clone($this, ['url' => $url, 'then' => $then, 'download' => $this->file?->keep()]);
    }

    /**
     * What a screen shows once, or null while a message is enough.
     *
     * @return array{message: string|null, lines: list<array{label: string, value: string, secret?: bool}>}|null
     */
    public function presented(): ?array
    {
        return $this->lines === [] ? null : ['message' => $this->text(), 'lines' => $this->lines];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            ...$this->data,
            ...$this->counts,
            'message' => $this->text(),
            'lines' => $this->lines,
            'url' => $this->url,
            'file' => $this->download,
            'then' => $this->then,
        ], fn(mixed $value, string $key): bool => array_key_exists($key, $this->data) || ($value !== null && $value !== []), ARRAY_FILTER_USE_BOTH);
    }
}
