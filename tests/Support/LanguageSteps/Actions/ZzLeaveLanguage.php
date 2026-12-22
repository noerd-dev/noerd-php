<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\LanguageSteps\Actions;

use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Action;
use Noerd\Resources\Core\NoerdLanguageResource;

final class ZzLeaveLanguage extends Action
{
    protected string $resource = NoerdLanguageResource::class;

    protected bool $destructive = true;

    public function description(): string
    {
        return 'Leads the screen elsewhere; changes nothing.';
    }

    public function handle(NoerdLanguage $language): void
    {
        $this->answer(url: '/zz-elsewhere');
    }
}
