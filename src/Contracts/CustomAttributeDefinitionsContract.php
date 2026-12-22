<?php

declare(strict_types=1);

namespace Noerd\Contracts;

use Noerd\Data\CustomAttributeField;

/**
 * The custom attributes a tenant defined for a model; read them only through this contract.
 */
interface CustomAttributeDefinitionsContract
{
    /**
     * The active definitions in the tenant of the call, in display order.
     *
     * @param  class-string  $modelClass
     * @return list<CustomAttributeField>
     */
    public function fieldsFor(string $modelClass): array;
}
