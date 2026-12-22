<?php

declare(strict_types=1);

namespace Noerd\CustomPages;

use Illuminate\Support\Str;
use LogicException;
use Noerd\CustomPages\Attributes\Tool;
use Noerd\Resources\Definition\BoundMethod;
use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\Field;
use Noerd\Resources\ResourceContext;
use ReflectionMethod;

/**
 * A method of a custom page marked #[Tool], as every channel offers and calls it.
 */
final readonly class CustomPageTool
{
    /** The input that names the record of the page on REST and MCP. */
    public const RECORD = 'id';

    /**
     * @param  list<string>|null  $channels
     */
    public function __construct(
        public string $name,
        public BoundMethod $method,
        public string $description,
        public bool $readOnly,
        public ?string $confirm,
        public bool $destructive,
        public ?string $message,
        public ?string $requires,
        public ?array $channels,
    ) {}

    /**
     * @throws LogicException  for a #[Tool] that cannot be called
     */
    public static function of(ReflectionMethod $method): ?self
    {
        $marker = ($method->getAttributes(Tool::class)[0] ?? null)?->newInstance();

        if (! $marker instanceof Tool) {
            return null;
        }

        $call = BoundMethod::of($method);

        if ($call->takesData()) {
            throw new LogicException(sprintf('%s::%s() names its inputs one by one, so a client knows them: there is no `array $data` of a tool.', $method->class, $method->getName()));
        }

        return new self(
            name: Str::snake($method->getName()),
            method: $call,
            description: $marker->description,
            readOnly: $marker->readOnly,
            confirm: match (true) {
                $marker->confirm === true => 'Are you sure?',
                is_string($marker->confirm) && $marker->confirm !== '' => $marker->confirm,
                default => null,
            },
            destructive: $marker->destructive,
            message: $marker->message,
            requires: $marker->requires,
            channels: $marker->channels === null ? null : ScreenChannels::known([ScreenChannels::KEY => $marker->channels]),
        );
    }

    /** Never on the REST API, which serves records only. */
    public function runsOn(string $channel): bool
    {
        return ResourceContext::runsSteps($channel) && ($this->channels === null || in_array($channel, $this->channels, true));
    }

    /**
     * @return list<Field>
     */
    public function inputs(): array
    {
        return $this->method->inputs;
    }
}
