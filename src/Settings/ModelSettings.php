<?php

declare(strict_types=1);

namespace Noerd\Settings;

use Illuminate\Database\Eloquent\Model;

/**
 * Settings that only store their fields; the YAML is named after the model.
 */
final class ModelSettings extends Settings
{
    /**
     * @param  class-string<Model>  $model
     */
    public function __construct(private readonly string $model) {}

    public function model(): string
    {
        return $this->model;
    }
}
