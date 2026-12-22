<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Noerd\Commands\Concerns\WritesHostAppConfigs;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The writers an install command adds entries to the app configs of the project with.
 */
class ZzAppConfigsWriter extends Command
{
    use WritesHostAppConfigs {
        ensureQuickMenuButton as public;
        ensureAppNavigation as public;
        ensureDetailRelations as public;
        ensureDetailActions as public;
        ensureDetailTabs as public;
        ensureDetailFields as public;
        ensureListColumns as public;
    }

    private BufferedOutput $buffer;

    public function __construct()
    {
        parent::__construct();

        $this->buffer = new BufferedOutput();
        $this->setOutput(new OutputStyle(new ArrayInput([]), $this->buffer));
    }

    public function printed(): string
    {
        return $this->buffer->fetch();
    }
}
