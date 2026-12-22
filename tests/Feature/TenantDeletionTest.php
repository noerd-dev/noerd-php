<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Noerd\Enums\Profile;
use Noerd\Events\TenantDeleting;
use Noerd\Events\TenantMemberRemoved;
use Noerd\Exceptions\DeletionBlockedException;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantDeletionService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->remaining, $this->tenant] = NoerdTenant::factory()->count(2)->create();
    $this->member = NoerdUser::factory()->create();
    $this->tenant->addMember($this->member, Profile::Admin->value);
    $this->selected = fn(NoerdUser $user): ?int => $user->userSetting()->value('selected_tenant_id');
});

it('deletes the tenant, ends every membership and keeps the accounts', function (): void {
    Event::fake([TenantMemberRemoved::class, TenantDeleting::class]);

    app(TenantDeletionService::class)->delete($this->tenant);

    expect(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeFalse()
        ->and(NoerdUser::query()->whereKey($this->member->id)->exists())->toBeTrue()
        ->and(($this->selected)($this->member))->toBeNull();

    Event::assertDispatched(TenantMemberRemoved::class, fn(TenantMemberRemoved $event): bool => $event->tenantId === $this->tenant->id && $event->userId === $this->member->id);
    Event::assertDispatched(TenantDeleting::class, fn(TenantDeleting $event): bool => $event->tenant->is($this->tenant));
});

it('selects another tenant of everybody who had selected it', function (): void {
    $this->remaining->addMember($this->member, Profile::User->value);
    $visitor = NoerdUser::factory()->create(['selected_tenant_id' => $this->tenant->id]);
    $this->remaining->addMember($visitor, Profile::User->value);
    $outsider = NoerdUser::factory()->create(['selected_tenant_id' => $this->tenant->id]);

    app(TenantDeletionService::class)->delete($this->tenant);

    expect(($this->selected)($this->member))->toBe($this->remaining->id)
        ->and(($this->selected)($visitor))->toBe($this->remaining->id)
        ->and(($this->selected)($outsider))->toBeNull();
});

it('lets the modules delete records their models keep otherwise', function (): void {
    $languages = fn(): int => NoerdLanguage::query()->ofTenant($this->tenant->id)->count();
    $deleteAll = fn() => NoerdLanguage::query()->ofTenant($this->tenant->id)->get()->each->delete();
    $left = null;
    Event::listen(TenantDeleting::class, function () use ($languages, $deleteAll, &$left): void {
        $deleteAll();
        $left = $languages();
    });

    expect(fn() => inTenant($this->tenant, $deleteAll))->toThrow(DeletionBlockedException::class)
        ->and($languages())->toBeGreaterThan(0);

    app(TenantDeletionService::class)->delete($this->tenant);

    expect($left)->toBe(0);
});

it('rolls the whole deletion back when a module fails', function (): void {
    Event::listen(TenantDeleting::class, fn() => throw new RuntimeException('Zz cleanup failed.'));

    expect(fn() => app(TenantDeletionService::class)->delete($this->tenant))->toThrow(RuntimeException::class, 'Zz cleanup failed.')
        ->and($this->tenant->users()->whereKey($this->member->id)->exists())->toBeTrue()
        ->and(($this->selected)($this->member))->toBe($this->tenant->id)
        ->and(TenantDeletionService::isDeleting($this->tenant->id))->toBeFalse();
});
