<?php

declare(strict_types=1);

namespace Noerd\Shell;

/**
 * The list or form a header tool is asked to show on, with its YAML and, on a form, the record.
 */
final readonly class HeaderToolContext
{
    public const LIST = 'list';

    public const DETAIL = 'detail';

    /**
     * @param  array<string, mixed>  $query  what selects the records of a list: search, filters, sort, view and scope
     * @param  string|null  $url  the address of the list without that state; null on a form, a picker and an embedded list
     */
    public function __construct(
        public string $view,
        public string $resource,
        public ?string $component,
        public ?string $modelClass = null,
        public int|string|null $modelId = null,
        public array $query = [],
        public ?string $url = null,
    ) {}
}
