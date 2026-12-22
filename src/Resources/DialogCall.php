<?php

declare(strict_types=1);

namespace Noerd\Resources;

use InvalidArgumentException;

/**
 * The dialog that follows another one.
 */
final readonly class DialogCall
{
    /**
     * @param  class-string<Dialog>  $dialog
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public string $dialog,
        public int|string|null $recordId,
        public array $arguments = [],
    ) {
        if (! is_subclass_of($dialog, Dialog::class)) {
            throw new InvalidArgumentException(sprintf('[%s] is no dialog: only a Dialog follows a dialog.', $dialog));
        }
    }
}
