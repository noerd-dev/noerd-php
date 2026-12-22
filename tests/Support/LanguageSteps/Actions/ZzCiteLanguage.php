<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\LanguageSteps\Actions;

use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Action;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Operation;

final class ZzCiteLanguage extends Action
{
    protected string $resource = NoerdLanguageResource::class;

    protected Operation $permission = Operation::Get;

    protected bool $bulk = true;

    public function description(): string
    {
        return 'Names the language to whoever may read it; changes nothing.';
    }

    public function handle(NoerdLanguage $language): void
    {
        $this->answer('Cited');
    }
}
