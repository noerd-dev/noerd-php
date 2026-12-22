<?php

declare(strict_types=1);

namespace Noerd\Data;

final class RelationFieldDefinition
{
    /**
     * @param  callable|null  $titleResolver
     * @param  array<string, string>  $scope  list parameter => field of the record
     * @param  list<string>  $recordFields
     * @param  array<string, scalar>  $filters  a value or `$field` of the record, left out while empty
     */
    public function __construct(
        public string $listRoute,
        public ?string $detailRoute = null,
        public ?string $modelClass = null,
        public mixed $titleResolver = null,
        public string $element = 'noerd::relation-field',
        public array $scope = [],
        public ?string $titleField = null,
        public array $recordFields = [],
        public array $filters = [],
    ) {}

    /**
     * @param  callable|string|null  $titleResolver
     * @param  array<string, string>  $scope
     * @param  list<string>  $recordFields
     * @param  array<string, scalar>  $filters
     */
    public static function model(
        string $listRoute,
        ?string $detailRoute = null,
        ?string $modelClass = null,
        callable|string|null $titleResolver = null,
        string $element = 'noerd::relation-field',
        array $scope = [],
        array $recordFields = [],
        array $filters = [],
    ): self {
        return new self(
            listRoute: $listRoute,
            detailRoute: $detailRoute,
            modelClass: $modelClass,
            titleResolver: is_string($titleResolver)
                ? static fn(mixed $model): mixed => data_get($model, $titleResolver)
                : $titleResolver,
            element: $element,
            scope: $scope,
            titleField: is_string($titleResolver) ? $titleResolver : null,
            recordFields: $recordFields,
            filters: $filters,
        );
    }
}
