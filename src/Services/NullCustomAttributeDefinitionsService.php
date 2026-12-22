<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Contracts\CustomAttributeDefinitionsContract;

/**
 * The default without a module managing custom attribute definitions: no model has any.
 */
final class NullCustomAttributeDefinitionsService implements CustomAttributeDefinitionsContract
{
    public function fieldsFor(string $modelClass): array
    {
        return [];
    }
}
