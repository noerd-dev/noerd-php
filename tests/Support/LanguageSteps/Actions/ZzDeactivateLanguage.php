<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\LanguageSteps\Actions;

use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Action;
use Noerd\Resources\Core\NoerdLanguageResource;

final class ZzDeactivateLanguage extends Action
{
    protected string $resource = NoerdLanguageResource::class;

    protected bool $bulk = true;

    protected bool $destructive = true;

    public function description(): string
    {
        return 'Deactivates the language.';
    }

    public function handle(NoerdLanguage $language): void
    {
        $language->forceFill(['is_active' => false])->save();
        $this->answer('Deactivated');
    }
}
