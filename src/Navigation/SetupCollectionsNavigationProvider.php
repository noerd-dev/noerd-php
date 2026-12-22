<?php

declare(strict_types=1);

namespace Noerd\Navigation;

use Illuminate\Support\Facades\Route;
use Noerd\Contracts\DynamicNavigationProviderContract;
use Noerd\Contracts\SetupCollectionDefinitionRepositoryContract;
use Noerd\Data\SetupCollectionDefinitionData;
use Noerd\Helpers\AccessHelper;

final class SetupCollectionsNavigationProvider implements DynamicNavigationProviderContract
{
    public function __construct(
        protected readonly SetupCollectionDefinitionRepositoryContract $repository,
    ) {}

    public function type(): string
    {
        return 'collections';
    }

    /**
     * @return array<int, array{key: string, title: string, link: string, icon: string}>
     */
    public function items(): array
    {
        if (! Route::has('noerd.collections.index') || ! AccessHelper::isAdmin()) {
            return [];
        }

        return $this->repository->all()
            ->map(fn(SetupCollectionDefinitionData $d) => [
                'key' => $d->filename,
                'title' => $d->listTitle,
                'url' => route('noerd.collections.index', ['collection' => $d->filename], false),
                'icon' => 'archive',
            ])
            ->values()
            ->toArray();
    }
}
