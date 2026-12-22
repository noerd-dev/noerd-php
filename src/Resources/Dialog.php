<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use Noerd\Contracts\NamesYaml;
use Noerd\Helpers\PackageYaml;

/**
 * A step that asks for its input in a dialog first: `handle()` names the fields it takes, or `array $data` for all.
 */
abstract class Dialog extends Step implements NamesYaml
{
    /**
     * The YAML of its form when it is not the one named after the class.
     */
    protected ?string $yaml = null;

    /**
     * The YAML of its form: $yaml, else `dialogs/{kebab-class}-dialog.yml` of its package.
     *
     * @throws LogicException
     */
    final public function yaml(): string
    {
        if ($this->yaml !== null) {
            return $this->yaml;
        }

        $name = Str::kebab(class_basename(static::class)) . '-dialog';

        return PackageYaml::component(static::class, 'dialogs', $name) ?? throw new LogicException(sprintf(
            'The dialog %s has no YAML: add app-configs/{app}/dialogs/%s.yml to %s.',
            static::class,
            $name,
            PackageYaml::packageRoot(static::class) ?? 'its package',
        ));
    }

    /**
     * A dialog without `$resource` is served by its own `Route::noerd()` line and MCP; it runs on no record.
     */
    final public function standsAlone(): bool
    {
        return ! $this->hasResource();
    }

    /**
     * The dialog that follows this one, offered only while the person may run it.
     *
     * @param  class-string<Dialog>  $dialog
     * @param  array<string, mixed>  $arguments
     */
    final protected function then(string $dialog, Model|int|string|null $record = null, array $arguments = []): void
    {
        $this->followWith(new DialogCall($dialog, $record instanceof Model ? $record->getKey() : $record, $arguments));
    }
}
