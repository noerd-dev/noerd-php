<?php

declare(strict_types=1);

namespace Noerd\Resources\Attributes;

use Attribute;

/**
 * Describes a parameter of a tool for every channel: its meaning and the rules beside its PHP type.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Input
{
    /**
     * @param  list<string>  $rules
     * @param  list<string>  $accept  the extensions a file may have
     * @param  int  $maxSize  the largest file in kilobytes
     */
    public function __construct(
        public string $description = '',
        public int|float|null $min = null,
        public int|float|null $max = null,
        public ?string $format = null,
        public ?string $pattern = null,
        public array $rules = [],
        public array $accept = [],
        public int $maxSize = 0,
    ) {}
}
