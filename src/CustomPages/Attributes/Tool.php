<?php

declare(strict_types=1);

namespace Noerd\CustomPages\Attributes;

use Attribute;

/**
 * Offers a method of a custom page on the channels its YAML opens; without it no channel can call the method.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Tool
{
    /**
     * @param  list<string>|null  $channels
     */
    public function __construct(
        public string $description,
        public bool $readOnly = false,
        public bool|string $confirm = false,
        public bool $destructive = false,
        public ?string $message = null,
        public ?string $requires = null,
        public ?array $channels = null,
    ) {}
}
