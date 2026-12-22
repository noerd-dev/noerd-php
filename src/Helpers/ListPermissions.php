<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Resources\ResourceList;

/**
 * Strip the list actions the current user may not use.
 *
 * @internal
 */
final class ListPermissions
{
    /**
     * A step or lookup needs its own permission, a "New" button create, another link write, the bulk delete delete.
     *
     * @param  array<string, mixed>  $listSettings
     * @param  list<string>  $steps  the steps the person may run
     * @return array<string, mixed>
     */
    public static function strip(array $listSettings, string $modelClass, array $steps): array
    {
        $canRead = AccessHelper::canReadObject($modelClass);
        $canCreate = $canRead && AccessHelper::canCreateObject($modelClass);
        $canWrite = $canRead && AccessHelper::canWriteObject($modelClass);

        if (isset($listSettings['actions']) && is_array($listSettings['actions'])) {
            $listSettings['actions'] = array_values(array_filter(
                $listSettings['actions'],
                fn(mixed $action): bool => is_array($action) && match (true) {
                    StepName::of($action) !== null => in_array(StepName::of($action), $steps, true),
                    isset($action['lookup']) => $canRead,
                    isset($action['route']) && ($action['in'] ?? 'modal') === 'modal' => $canCreate,
                    default => $canWrite,
                },
            ));

            if ($listSettings['actions'] === []) {
                unset($listSettings['actions']);
            }
        }

        if (isset($listSettings['bulkActions']) && is_array($listSettings['bulkActions'])) {
            $listSettings['bulkActions'] = array_values(array_filter(
                $listSettings['bulkActions'],
                fn(mixed $action): bool => is_array($action)
                    && (StepName::of($action) !== null ? in_array(StepName::of($action), $steps, true) : $canWrite),
            ));
        }

        if (ResourceList::offersBulkDelete($listSettings) && ! ($canRead && AccessHelper::canDeleteObject($modelClass))) {
            unset($listSettings[ResourceList::BULK_DELETE]);
        }

        return $listSettings;
    }
}
