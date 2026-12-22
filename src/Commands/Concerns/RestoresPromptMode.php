<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

/**
 * A called command with `--no-interaction` switches prompts off for the whole process, so later prompts answer unasked.
 */
trait RestoresPromptMode
{
    protected function restorePrompts(): void
    {
        $this->configurePrompts($this->input);
    }
}
