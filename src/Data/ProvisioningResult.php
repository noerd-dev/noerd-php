<?php

declare(strict_types=1);

namespace Noerd\Data;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Info;
use Illuminate\Console\View\Components\Warn;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * The changes a provisioning step made and the notices about what it skipped.
 *
 * @internal
 */
final class ProvisioningResult
{
    /** @var list<string> */
    private array $changes = [];

    /** @var list<string> */
    private array $notices = [];

    public function changed(string $change): self
    {
        $this->changes[] = $change;

        return $this;
    }

    public function notice(string $notice): self
    {
        $this->notices[] = $notice;

        return $this;
    }

    public function merge(self $other): self
    {
        $this->changes = [...$this->changes, ...$other->changes()];
        $this->notices = [...$this->notices, ...$other->notices()];

        return $this;
    }

    /**
     * @return list<string>
     */
    public function changes(): array
    {
        return $this->changes;
    }

    /**
     * @return list<string>
     */
    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * Print the changes and notices on the console; silent in the test suite.
     */
    public function report(): void
    {
        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            return;
        }

        $output = new OutputStyle(new ArgvInput(), new ConsoleOutput());

        foreach ($this->changes as $change) {
            (new Info($output))->render($change);
        }

        foreach ($this->notices as $notice) {
            (new Warn($output))->render($notice);
        }
    }
}
