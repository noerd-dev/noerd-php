<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * What a write says to the person once, on every channel. Never stored.
 */
final class RecordAnswer
{
    public const SESSION = 'noerd.record-answer';

    /** @var WeakMap<Model, array{message: string|null, lines: list<array{label: string, value: string, secret?: bool}>}> */
    private WeakMap $answers;

    public function __construct()
    {
        $this->answers = new WeakMap();
    }

    /**
     * @param  list<array{label: string, value: string, secret?: bool}>  $lines
     */
    public function give(Model $record, ?string $message, array $lines = []): void
    {
        $this->answers[$record] = ['message' => $message, 'lines' => $lines];
    }

    /**
     * @return array{message: string|null, lines: list<array{label: string, value: string, secret?: bool}>}|null
     */
    public function of(Model $record): ?array
    {
        return $this->answers[$record] ?? null;
    }
}
