<?php

declare(strict_types=1);

namespace Noerd\CustomPages;

/**
 * What a #[Tool] answered: its return value, and what it told with `answer()` or its `message`.
 */
final readonly class ToolAnswer
{
    public function __construct(
        public mixed $value,
        public ?string $message = null,
        public ?string $url = null,
    ) {}
}
