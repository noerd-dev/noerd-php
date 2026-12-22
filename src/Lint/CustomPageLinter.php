<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Noerd\CustomPages\CustomPage;
use Noerd\CustomPages\CustomPageGateway;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Services\ScreenAccessService;
use Throwable;

/**
 * Lints the tools of the custom pages: a writing one needs something that says who may run it, or it is refused.
 *
 * @internal
 */
final class CustomPageLinter
{
    public function __construct(
        private readonly CustomPageDirectoryService $customPageDirectoryService,
        private readonly ScreenAccessService $screenAccessService,
    ) {}

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        $issues = [];

        foreach ($this->customPageDirectoryService->all() as $class) {
            try {
                $issues = [...$issues, ...$this->unguardedTools(app($class))];
            } catch (Throwable) {
                // A page that cannot be read is reported by the check of its YAML.
                continue;
            }
        }

        return $issues;
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function unguardedTools(CustomPage $custom): array
    {
        $rule = $this->screenAccessService->ruleOf('custom', $custom->yaml());

        if ($custom->resource() !== null || $rule === null || CustomPageGateway::guardsWritesByAccess($rule)) {
            return [];
        }

        $issues = [];

        foreach ($custom->tools() as $tool) {
            if (! $tool->readOnly && $tool->requires === null) {
                $issues[] = [
                    'file' => $custom::class,
                    'location' => $tool->name,
                    'severity' => ConfigLinter::ERROR,
                    'message' => 'The tool writes, but the page has no $record and the tool no `requires:`, so it is refused on every channel. Name an action permission, give the page `access: admin` or `access: profile`, or mark it readOnly.',
                ];
            }
        }

        return $issues;
    }
}
