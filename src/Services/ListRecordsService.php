<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Noerd\Http\ResourceListing;
use Noerd\Layout\ListCellFormatter;
use Noerd\Resources\ResourceExport;

/**
 * Every record a list of the screen selects, for a module that writes it into a file.
 */
final class ListRecordsService
{
    /**
     * The columns the person sees, the labels translated, and every record behind all pages.
     *
     * @param  array<string, mixed>  $query  the query string of the list (`HeaderToolContext::$query`)
     *
     * @throws AuthorizationException
     */
    public function read(string $resource, array $query = []): ResourceExport
    {
        return (new ResourceListing($resource, Request::create('/', parameters: $query), ''))->records();
    }

    /**
     * A value of a row as the list shows it, as plain text.
     *
     * @param  array<string, mixed>  $column
     */
    public function text(mixed $value, array $column): string
    {
        return ListCellFormatter::format($value, $column);
    }
}
