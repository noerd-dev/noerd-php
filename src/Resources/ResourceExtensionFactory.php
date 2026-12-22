<?php

declare(strict_types=1);

namespace Noerd\Resources;

/**
 * Adds an extension to every resource; null leaves the type alone.
 */
interface ResourceExtensionFactory
{
    public function extensionFor(Resource $resource): ?ResourceExtension;
}
