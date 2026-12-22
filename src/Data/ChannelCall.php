<?php

declare(strict_types=1);

namespace Noerd\Data;

/**
 * One thing a channel offers: a page, a REST request or an MCP tool.
 */
final readonly class ChannelCall
{
    /**
     * @param  class-string|null  $owner
     * @param  list<string>  $apps
     */
    public function __construct(
        public string $channel,
        public string $call,
        public ?string $resource,
        public string $kind,
        public string $name,
        public string $description = '',
        public ?string $settings = null,
        public ?string $owner = null,
        public array $apps = [],
        public ?string $custom = null,
        public ?string $dialog = null,
    ) {}
}
