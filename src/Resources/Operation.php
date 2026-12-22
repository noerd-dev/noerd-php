<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdUser;

/**
 * The operations of a resource, each guarded by the matching object permission of its model.
 */
enum Operation: string
{
    case List = 'list';
    case Get = 'get';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';

    /**
     * @param  class-string  $modelClass
     */
    public function permittedAs(string $modelClass, NoerdUser $user, int $tenantId): bool
    {
        return match ($this) {
            self::List, self::Get => AccessHelper::canReadObjectAs($user, $tenantId, $modelClass),
            self::Create => AccessHelper::canCreateObjectAs($user, $tenantId, $modelClass),
            self::Update => AccessHelper::canWriteObjectAs($user, $tenantId, $modelClass),
            self::Delete => AccessHelper::canDeleteObjectAs($user, $tenantId, $modelClass),
        };
    }
}
