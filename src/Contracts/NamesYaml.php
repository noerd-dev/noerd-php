<?php

declare(strict_types=1);

namespace Noerd\Contracts;

/**
 * A class behind one page whose YAML says who may use it and on which channels it exists.
 */
interface NamesYaml
{
    /**
     * The component of the YAML (`crm::crm-settings`).
     */
    public function yaml(): ?string;
}
