<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\LanguageSteps\Actions;

use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Action;
use Noerd\Resources\Core\NoerdLanguageResource;

final class ZzPingLanguage extends Action
{
    protected string $resource = NoerdLanguageResource::class;

    protected bool|string $confirm = 'Really?';

    public function description(): string
    {
        return 'Answers with a message naming the language; changes nothing.';
    }

    public function handle(NoerdLanguage $language): void
    {
        $this->answer("Pinged {$language->getKey()}");
    }
}
