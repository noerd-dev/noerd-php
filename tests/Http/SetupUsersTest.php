<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Noerd\Enums\Profile;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdLogin;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Notifications\AddedToTenantNotification;
use Noerd\Notifications\EmailAddressChangedNotification;
use Noerd\Resources\Core\NoerdUserResource;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Services\ImpersonationService;
use Noerd\Services\NoerdUserAccountService;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

function zzSetupMember(NoerdTenant $tenant, array $attributes = [], Profile $profile = Profile::User): NoerdUser
{
    $user = NoerdUser::factory()->create($attributes);
    $tenant->addMember($user, $profile->value);

    return $user;
}

/**
 * What the form of a new account sends.
 */
function zzNewAccount(NoerdTenant $tenant, array $values = []): array
{
    return ['record' => [
        'name' => 'Nora New',
        'email' => 'nora@example.com',
        'locale' => 'en',
        'format_locale' => 'de-DE',
        'memberships' => [$tenant->id => ['has_access' => true, 'profile' => Profile::User->value]],
        ...$values,
    ]];
}

beforeEach(function (): void {
    $this->admin = NoerdUser::factory()->adminUser()->create(['name' => 'Tina Tenant']);
    $this->tenant = $this->admin->tenants()->first();
    $this->actingAs($this->admin);
    $this->fakeUserScreens();
});

describe('the setup area', function (): void {
    it('refuses a person who administers nothing', function (string $route): void {
        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());

        $this->get(route($route))->assertForbidden();
    })->with(['noerd.setup', 'noerd.users.index', 'noerd.tenants.index', 'noerd.tenant-apps', 'noerd.languages.index', 'noerd.system-settings']);
});

describe('the list', function (): void {
    it('shows the members of the administered tenants with the tenant filter', function (): void {
        zzSetupMember($this->tenant, ['name' => 'Mia Member', 'email' => 'mia@example.com']);
        zzSetupMember(NoerdTenant::factory()->create(), ['name' => 'Fred Foreign']);

        $this->get(route('noerd.users.index'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/NoerdUsersList')
                ->where('list.title', 'Zz Accounts')
                ->has('list.rows', 2)
                ->where('list.header.filters.0.field', 'tenant_id')
                ->has('list.header.filters.0.options', 1)
                ->where('list.header.filters.0.options.0.value', (string) $this->tenant->id)
                ->where('list.rows.0.cells', fn($cells) => collect($cells)->firstWhere('kind', 'rowActions')['actions'][0]['url']
                    === route('noerd.users.action', ['modelId' => collect($page->toArray()['props']['list']['rows'])->first()['id'], 'action' => 'login_as_user'], false)));
    });

    it('is the start page of the setup app', function (): void {
        $this->get(route('noerd.setup'))->assertRedirect(route('noerd.users.index', absolute: false));

        $this->get(route('noerd.users.index'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page->component('noerd/NoerdUsersList')->where('shell.selectedApp', TenantHelper::SETUP_APP));
    });

    it('narrows to one tenant, and to the accounts without one for a super admin', function (): void {
        $super = NoerdUser::factory()->superAdmin()->adminUser()->create();
        $this->actingAs($super);
        $other = NoerdTenant::factory()->create();
        zzSetupMember($other, ['name' => 'Olga Other']);
        NoerdUser::factory()->create(['name' => 'Lost Soul']);

        $this->get(route('noerd.users.index', ['filter' => ['tenant_id' => $other->id]]))
            ->assertInertia(fn(AssertableInertia $page) => $page->has('list.rows', 1)->where('list.header.filters.0.value', (string) $other->id));

        Inertia::flushShared();

        $this->get(route('noerd.users.index', ['filter' => ['tenant_id' => NoerdUserResource::WITHOUT_TENANT]]))
            ->assertInertia(fn(AssertableInertia $page) => $page->has('list.rows', 1));
    });

    it('never lists the accounts of a tenant the administrator does not administer', function (): void {
        $foreign = NoerdTenant::factory()->create();
        zzSetupMember($foreign);

        $this->get(route('noerd.users.index', ['filter' => ['tenant_id' => $foreign->id]]))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->has('list.rows', 1)
                ->where('list.rows.0.id', (string) $this->admin->id)
                ->where('list.header.filters.0.value', ''));
    });

    it('sorts by the last login, the newest login of each account counting', function (): void {
        $recent = zzSetupMember($this->tenant, ['name' => 'Recent Rita']);
        $earlier = zzSetupMember($this->tenant, ['name' => 'Earlier Erik']);
        NoerdLogin::factory()->for($recent, 'user')->create(['created_at' => now()->subDays(10)]);
        NoerdLogin::factory()->for($recent, 'user')->create(['created_at' => now()->subDay()]);
        NoerdLogin::factory()->for($earlier, 'user')->create(['created_at' => now()->subDays(5)]);
        NoerdLogin::factory()->for($earlier, 'user')->create(['created_at' => now(), 'impersonated_by_id' => $this->admin->id]);

        $ids = fn(string $direction): array => collect($this->get(route('noerd.users.index', ['sort' => 'last_login_at', 'direction' => $direction]))
            ->assertOk()
            ->inertiaProps('list.rows'))->pluck('id')->all();

        expect($ids('desc'))->toBe([(string) $recent->id, (string) $earlier->id, (string) $this->admin->id])
            ->and($ids('asc'))->toBe([(string) $this->admin->id, (string) $earlier->id, (string) $recent->id]);
    });
});

describe('the form', function (): void {
    it('offers a new account its language, the invitation and the tenants to set', function (): void {
        $this->get(route('noerd.users.create'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/NoerdUserDetail')
                ->where('detail.page.modelId', null)
                ->where('detail.page.canDelete', false)
                ->where('detail.record.send_password_reset_mail', true)
                ->where("detail.record.memberships.{$this->tenant->id}.has_access", false)
                ->where('detail.form.fields', fn($fields) => collect($fields)->contains('locale') && collect($fields)->contains('memberships') && ! collect($fields)->contains('username'))
                ->has('detail.form.tabs', 0));
    });

    it('shows the username only while usernames are switched on', function (): void {
        config(['noerd.features.username_login' => true]);

        $this->get(route('noerd.users.create'))
            ->assertInertia(fn(AssertableInertia $page) => $page->where('detail.form.fields', fn($fields) => collect($fields)->contains('username')));
    });

    it('locks the account fields of another person for a tenant admin', function (): void {
        $member = zzSetupMember($this->tenant, ['name' => 'Mia Member']);

        $this->get(route('noerd.users.edit', ['modelId' => $member->id]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('detail.record.name', 'Mia Member')
                ->where("detail.record.memberships.{$this->tenant->id}.has_access", true)
                ->where('detail.form.fields', ['memberships'])
                ->where('detail.page.canDelete', true)
                ->where('detail.page.deleteLabel', __('Remove from tenant'))
                ->has('detail.form.tabs', 0)
                ->where('detail.page.actions', []));
    });

    it('lets a super admin edit the account, set the password and delete it', function (): void {
        $this->actingAs(NoerdUser::factory()->superAdmin()->adminUser()->create());
        $member = zzSetupMember($this->tenant);

        $this->get(route('noerd.users.edit', ['modelId' => $member->id]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('detail.form.fields', fn($fields) => collect($fields)->contains('name') && collect($fields)->contains('email'))
                ->has('detail.form.tabs', 0)
                ->where('detail.page.actions.0.link.url', route('noerd.users.password', ['modelId' => $member->id], false))
                ->where('detail.page.actions.1.link.url', route('noerd.users.account.delete', ['modelId' => $member->id], false)));
    });

    it('offers a tenant admin neither the password nor the deletion of their own account', function (): void {
        $this->get(route('noerd.users.edit', ['modelId' => $this->admin->id]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page->has('detail.page.actions', 0));
    });

    it('locks the own sign-in names, which only the profile changes', function (bool $superAdmin): void {
        $this->admin->forceFill(['super_admin' => $superAdmin])->save();
        $address = $this->admin->email;

        $this->get(route('noerd.users.edit', ['modelId' => $this->admin->id]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page->where('detail.form.fields', fn($fields) => collect($fields)->all() === ['name', 'memberships']));

        $noerdUserAccountService = app(NoerdUserAccountService::class);

        expect(fn() => $noerdUserAccountService->update($this->admin, $this->admin, $this->tenant->id, ['email' => 'taken-over@example.com']))->toThrow(ValidationException::class);

        config(['noerd.features.username_login' => true]);
        expect(fn() => $noerdUserAccountService->update($this->admin, $this->admin, $this->tenant->id, ['username' => 'taken-over']))->toThrow(ValidationException::class);

        $noerdUserAccountService->update($this->admin, $this->admin, $this->tenant->id, ['name' => 'Tina Renamed', 'email' => mb_strtoupper($address)]);

        expect($this->admin->fresh())->name->toBe('Tina Renamed')->email->toBe($address);
    })->with(['a tenant admin' => false, 'a super admin' => true]);

    it('tells the previous address when a super admin changes the one of another person', function (): void {
        Notification::fake();
        $this->actingAs(NoerdUser::factory()->superAdmin()->adminUser()->create());
        $member = zzSetupMember($this->tenant, ['email' => 'old@example.com', 'email_verified_at' => now()]);
        $save = fn(array $record) => $this->put(route('noerd.users.update', ['modelId' => $member->id]), ['record' => $record])->assertSessionHasNoErrors();

        $save(['name' => 'Renamed', 'email' => 'old@example.com', 'memberships' => []]);
        Notification::assertNothingSent();
        expect($member->fresh()->email_verified_at)->not->toBeNull();

        $save(['name' => 'Renamed', 'email' => 'new@example.com', 'memberships' => []]);

        expect($member->fresh())->email->toBe('new@example.com')->email_verified_at->toBeNull();
        Notification::assertSentOnDemand(
            EmailAddressChangedNotification::class,
            fn(EmailAddressChangedNotification $notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'old@example.com' && $notification->newAddress === 'new@example.com',
        );
    });

    it('refuses the account of a tenant the administrator does not administer', function (): void {
        $foreign = zzSetupMember(NoerdTenant::factory()->create());

        $this->get(route('noerd.users.edit', ['modelId' => $foreign->id]))->assertNotFound();
        $this->put(route('noerd.users.update', ['modelId' => $foreign->id]), ['record' => ['memberships' => []]])->assertNotFound();
        $this->delete(route('noerd.users.destroy', ['modelId' => $foreign->id]))->assertNotFound();
    });

    it('refuses a super admin account to a tenant admin, even inside their tenant', function (): void {
        $super = NoerdUser::factory()->superAdmin()->create();
        $this->tenant->addMember($super, Profile::User->value);

        $this->get(route('noerd.users.edit', ['modelId' => $super->id]))->assertNotFound();
        $this->put(route('noerd.users.update', ['modelId' => $super->id]), ['record' => ['memberships' => []]])->assertNotFound();
    });

    it('answers a missing account with 404', function (): void {
        $this->get(route('noerd.users.edit', ['modelId' => 999999]))->assertNotFound();
    });
});

describe('saving an account', function (): void {
    it('creates an account in the chosen tenant', function (): void {
        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['send_password_reset_mail' => false]))->assertRedirect();

        expect(NoerdUser::where('email', 'nora@example.com')->firstOrFail()->tenants()->pluck('noerd_tenants.id')->all())->toBe([$this->tenant->id]);
    });

    it('needs a tenant for a new account', function (): void {
        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['memberships' => [$this->tenant->id => ['has_access' => false, 'profile' => Profile::User->value]]]))->assertSessionHasErrors('memberships');

        expect(NoerdUser::where('email', 'nora@example.com')->exists())->toBeFalse();
    });

    it('requires the username while usernames are switched on', function (): void {
        config(['noerd.features.username_login' => true]);

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant))->assertSessionHasErrors('username');

        expect(NoerdUser::where('email', 'nora@example.com')->exists())->toBeFalse();
    });

    it('marks the name a person signs in with as required', function (bool $usernames, string $required, array $others): void {
        config(['noerd.features.username_login' => $usernames]);

        $fields = collect($this->get(route('noerd.users.create'))->assertOk()->inertiaProps()['detail']['form']['panels'])->pluck('block.fields')->flatten(1)->keyBy('name');

        expect($fields[$required]['field']['required'] ?? false)->toBeTrue();

        foreach ($others as $other) {
            expect($fields[$other]['field']['required'] ?? false)->toBeFalse();
        }
    })->with([[true, 'username', ['email']], [false, 'email', []]]);

    it('refuses an e-mail address another account holds while usernames are switched on', function (): void {
        config(['noerd.features.username_login' => true]);
        NoerdUser::factory()->create(['email' => 'taken@example.com', 'username' => 'taken']);

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['username' => 'nora', 'email' => 'taken@example.com']))->assertSessionHasErrors('email');

        expect(NoerdUser::where('username', 'nora')->exists())->toBeFalse();
    });

    it('makes the address of a new account its username while usernames are off', function (): void {
        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['email' => 'Nora@Example.com']))->assertRedirect()->assertSessionHasNoErrors();

        expect(NoerdUser::where('email', 'nora@example.com')->value('username'))->toBe('nora@example.com');
    });

    it('refuses an address that is the username of another account while usernames are off', function (): void {
        config(['noerd.features.username_login' => true]);
        NoerdUser::factory()->create(['email' => 'other@example.com', 'username' => 'nora@example.com']);
        config(['noerd.features.username_login' => false]);

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant))->assertSessionHasErrors('email');
    });

    it('accepts an e-mail address as the username', function (): void {
        config(['noerd.features.username_login' => true]);

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['username' => 'Nora@Example.com', 'email' => null]))->assertRedirect()->assertSessionHasNoErrors();

        expect(NoerdUser::where('username', 'nora@example.com')->value('email'))->toBeNull();
    });

    it('shows the password of an account without e-mail once', function (): void {
        config(['noerd.features.username_login' => true]);

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['name' => 'Uwe Username', 'username' => 'uwe', 'email' => null]))->assertRedirect();

        $created = NoerdUser::where('username', 'uwe')->firstOrFail();
        $answer = $this->get(route('noerd.users.edit', ['modelId' => $created->id]))->assertOk()->inertiaProps('detail.answer');

        expect($answer['lines'][0]['secret'])->toBeTrue()
            ->and(Hash::check($answer['lines'][0]['value'], $created->fresh()->password))->toBeTrue()
            ->and($this->get(route('noerd.users.edit', ['modelId' => $created->id]))->inertiaProps('detail.answer'))->toBeNull();
    });

    it('adds an existing account to a tenant, but changes no membership it holds', function (): void {
        Notification::fake();
        $colleague = zzSetupMember($this->tenant, ['email' => 'nora@example.com'], Profile::Admin);
        $second = NoerdTenant::factory()->create();
        $second->addMember($this->admin, Profile::Admin->value);
        $this->admin->unsetRelations();
        $user = ['has_access' => true, 'profile' => Profile::User->value];

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['memberships' => [$this->tenant->id => $user, $second->id => $user]]))
            ->assertSessionHasErrors(['email' => __('This person is a member of :tenants already. Change the profile in their account.', ['tenants' => $this->tenant->name])]);

        expect($colleague->tenants()->pluck('profile_key', 'noerd_tenants.id')->all())->toBe([$this->tenant->id => Profile::Admin->value]);

        $this->post(route('noerd.users.store'), zzNewAccount($second))->assertSessionHasNoErrors();

        expect($colleague->tenants()->pluck('profile_key', 'noerd_tenants.id')->all())->toEqual([$this->tenant->id => Profile::Admin->value, $second->id => Profile::User->value]);
    });

    it('names the username of a person who is a member already while usernames are switched on', function (): void {
        config(['noerd.features.username_login' => true]);
        zzSetupMember($this->tenant, ['username' => 'uwe', 'email' => null]);

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['username' => 'uwe', 'email' => null]))->assertSessionHasErrors('username');
    });

    it('mails a person who is added to another tenant, once', function (): void {
        Notification::fake();
        $member = zzSetupMember($this->tenant);
        $second = NoerdTenant::factory()->create(['name' => 'Second Inc.']);
        $second->addMember($this->admin, Profile::Admin->value);
        $this->admin->unsetRelations();
        $save = fn() => $this->put(route('noerd.users.update', ['modelId' => $member->id]), ['record' => ['memberships' => [
            $this->tenant->id => ['has_access' => true, 'profile' => Profile::User->value],
            $second->id => ['has_access' => true, 'profile' => Profile::User->value],
        ]]])->assertSessionHasNoErrors();

        $save();
        $save();

        Notification::assertSentToTimes($member, AddedToTenantNotification::class, 1);
        expect($member->tenants()->whereKey($second->id)->exists())->toBeTrue();
    });

    it('changes the membership but not the name of another person for a tenant admin', function (): void {
        $member = zzSetupMember($this->tenant, ['name' => 'Mia Member']);

        $this->put(route('noerd.users.update', ['modelId' => $member->id]), ['record' => [
            'name' => 'Hacked',
            'memberships' => [$this->tenant->id => ['has_access' => true, 'profile' => Profile::Admin->value]],
        ]])->assertRedirect();

        expect($member->fresh()->name)->toBe('Mia Member')
            ->and($member->tenants()->first()->pivot->profile_key)->toBe(Profile::Admin->value);
    });

    it('never sets a membership of a tenant the administrator does not administer', function (): void {
        $member = zzSetupMember($this->tenant);
        $foreign = NoerdTenant::factory()->create();

        $this->put(route('noerd.users.update', ['modelId' => $member->id]), ['record' => [
            'memberships' => [
                $this->tenant->id => ['has_access' => true, 'profile' => Profile::Admin->value],
                $foreign->id => ['has_access' => true, 'profile' => Profile::Admin->value],
            ],
        ]]);

        expect($member->tenants()->pluck('profile_key', 'noerd_tenants.id')->all())->toBe([$this->tenant->id => Profile::Admin->value]);
    });
});

describe('a project with one tenant', function (): void {
    beforeEach(fn() => config(['noerd.tenants.enabled' => false]));

    it('filters the list of a super admin by access and offers a tenant admin no filter', function (): void {
        $this->get(route('noerd.users.index'))
            ->assertInertia(fn(AssertableInertia $page) => $page->has('list.header.filters', 0));

        $super = NoerdUser::factory()->superAdmin()->create(['selected_tenant_id' => $this->tenant->id]);
        $this->tenant->addMember($super, Profile::Admin->value);
        $this->actingAs($super);
        Inertia::flushShared();

        $this->get(route('noerd.users.index'))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.header.filters.0.field', 'tenant_id')
                ->where('list.header.filters.0.options', fn($options) => collect($options)->pluck('label', 'value')->all() === [$this->tenant->id => __('With access'), NoerdUserResource::WITHOUT_TENANT => __('Without access')]));
    });

    it('gives a new account access and shows its profile alone', function (): void {
        $this->get(route('noerd.users.create'))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where("detail.record.memberships.{$this->tenant->id}.has_access", true)
                ->where('detail.form.panels.0.block.fields', fn($fields) => collect($fields)->contains(
                    fn($entry) => ($entry['field']['type'] ?? null) === 'tenantAccess' && ($entry['field']['single'] ?? false) === true && $entry['field']['label'] === 'Profile',
                )));

        $this->post(route('noerd.users.store'), Arr::except(zzNewAccount($this->tenant), 'record.memberships'))->assertRedirect()->assertSessionHasNoErrors();

        expect(NoerdUser::where('email', 'nora@example.com')->first()->tenants()->whereKey($this->tenant->id)->value('profile_key'))->toBe(Profile::User->value);
    });

    it('changes the profile of a member, whether the access is sent along or not', function (array $access): void {
        $member = zzSetupMember($this->tenant, [], Profile::Admin);

        $this->put(route('noerd.users.update', ['modelId' => $member->id]), ['record' => [
            'memberships' => [$this->tenant->id => [...$access, 'profile' => Profile::User->value]],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        expect($member->tenants()->whereKey($this->tenant->id)->value('profile_key'))->toBe(Profile::User->value);
    })->with(['sent' => [['has_access' => true]], 'left out' => [[]]]);

    it('gives an account without access one only when its profile is chosen', function (): void {
        $super = NoerdUser::factory()->superAdmin()->create(['selected_tenant_id' => $this->tenant->id]);
        $this->tenant->addMember($super, Profile::Admin->value);
        $this->actingAs($super);
        $former = NoerdUser::factory()->create(['name' => 'Fia Former']);

        $shown = $this->get(route('noerd.users.edit', ['modelId' => $former->id]))
            ->assertInertia(fn(AssertableInertia $page) => $page->where('detail.form.panels.0.block.fields', fn($fields) => collect($fields)->contains(
                fn($entry) => ($entry['field']['profileOptions'][0] ?? null) === ['value' => '', 'label' => __('No access')],
            )))
            ->inertiaProps('detail.record');

        expect($shown['memberships'])->toBe([$this->tenant->id => ['has_access' => false, 'profile' => '']]);

        $save = fn(array $record) => $this->put(route('noerd.users.update', ['modelId' => $former->id]), ['record' => [...$shown, ...$record]])->assertSessionHasNoErrors();
        $save(['name' => 'Fia Renamed']);

        expect($former->fresh()->name)->toBe('Fia Renamed')
            ->and($former->tenants()->exists())->toBeFalse();

        $save(['memberships' => [$this->tenant->id => ['has_access' => true, 'profile' => Profile::User->value]]]);

        expect($former->tenants()->value('profile_key'))->toBe(Profile::User->value);
    });

    it('never offers a member "No access" as a profile', function (): void {
        $member = zzSetupMember($this->tenant);

        $this->get(route('noerd.users.edit', ['modelId' => $member->id]))
            ->assertInertia(fn(AssertableInertia $page) => $page->where('detail.form.panels.0.block.fields', fn($fields) => collect($fields)
                ->flatMap(fn($entry) => $entry['field']['profileOptions'] ?? [])->pluck('value')->doesntContain('')));
    });

    it('refuses to add a person who has access already and keeps their profile', function (): void {
        $this->admin->forceFill(['email' => 'tina@example.com'])->save();

        $this->post(route('noerd.users.store'), zzNewAccount($this->tenant, ['email' => 'tina@example.com']))->assertSessionHasErrors('email');

        expect($this->admin->tenants()->value('profile_key'))->toBe(Profile::Admin->value);
    });

    it('calls the removal of a member "Remove access"', function (): void {
        $member = zzSetupMember($this->tenant);

        $this->get(route('noerd.users.edit', ['modelId' => $member->id]))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('detail.page.deleteLabel', __('Remove access'))
                ->where('detail.page.deleteMessage', __("Remove this user's access?")));

        $this->withHeaders(TestCase::FRAME_VISIT)
            ->delete(route('noerd.users.destroy', ['modelId' => $member->id]))
            ->assertJsonPath('flash.message', __('Access removed'));

        expect($member->tenants()->count())->toBe(0);
    });

    it('names no tenant when an account is deleted', function (): void {
        $super = NoerdUser::factory()->superAdmin()->create(['selected_tenant_id' => $this->tenant->id]);
        $this->tenant->addMember($super, Profile::Admin->value);
        $this->actingAs($super);
        $member = zzSetupMember($this->tenant);

        $this->get(route('noerd.users.account.delete', ['modelId' => $member->id]))
            ->assertInertia(fn(AssertableInertia $page) => $page->component('noerd/setup/UserDelete')->where('tenants', null));
    });
});

describe('removing a member from the tenant', function (): void {
    it('ends the membership and keeps the account', function (): void {
        $member = zzSetupMember($this->tenant);

        $this->delete(route('noerd.users.destroy', ['modelId' => $member->id]))->assertRedirect(route('noerd.users.index', absolute: false));

        expect($member->fresh())->not->toBeNull()
            ->and($member->tenants()->count())->toBe(0);
    });

    it('never removes the administrator themselves', function (): void {
        $this->delete(route('noerd.users.destroy', ['modelId' => $this->admin->id]))->assertSessionHas('inertia.flash_data.error');

        expect($this->admin->tenants()->count())->toBe(1);
    });

    it('refuses a super admin who is no administrator of the tenant', function (): void {
        $super = NoerdUser::factory()->superAdmin()->create(['selected_tenant_id' => $this->tenant->id]);
        $this->tenant->addMember($super, Profile::User->value);
        $this->actingAs($super);

        $this->delete(route('noerd.users.destroy', ['modelId' => $this->admin->id]))->assertForbidden();

        expect($this->admin->tenants()->count())->toBe(1);
    });
});

describe('login as user', function (): void {
    it('signs the administrator in as a member of the selected tenant, and back', function (): void {
        $member = zzSetupMember($this->tenant, ['name' => 'Mia Member']);

        $this->post(route('noerd.users.action', ['modelId' => $member->id, 'action' => 'login_as_user']))
            ->assertRedirect(route('noerd.apps'));

        expect(NoerdAuth::id())->toBe($member->id)
            ->and(ImpersonationService::active())->toBeTrue();

        Inertia::flushShared();

        $this->get(route('noerd.apps'))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('shell.banners.impersonation.userName', 'Mia Member')
                ->where('shell.banners.impersonation.stopUrl', route('noerd.impersonation.stop', absolute: false)));

        $this->post(route('noerd.impersonation.stop'))->assertRedirect(route('noerd.apps'));

        expect(NoerdAuth::id())->toBe($this->admin->id)
            ->and(ImpersonationService::active())->toBeFalse();
    });

    it('counts as a login of neither account', function (): void {
        $member = zzSetupMember($this->tenant);
        $never = zzSetupMember($this->tenant);
        NoerdLogin::query()->delete();
        $own = NoerdLogin::factory()->for($member, 'user')->create(['created_at' => now()->subDays(3)]);

        foreach ([$member, $never] as $target) {
            $this->post(route('noerd.users.action', ['modelId' => $target->id, 'action' => 'login_as_user']))->assertRedirect(route('noerd.apps'));
            $this->post(route('noerd.impersonation.stop'))->assertRedirect(route('noerd.apps'));
        }

        expect(NoerdLogin::query()->where('impersonated_by_id', $this->admin->id)->count())->toBe(2)
            ->and($member->fresh()->latestLogin->id)->toBe($own->id)
            ->and($never->fresh()->latestLogin)->toBeNull()
            ->and($this->admin->fresh()->latestLogin)->toBeNull();
    });

    it('signs a super admin in as a member of a tenant they do not belong to', function (): void {
        $super = NoerdUser::factory()->superAdmin()->adminUser()->create();
        $this->actingAs($super);
        $elsewhereTenant = NoerdTenant::factory()->create();
        $elsewhere = zzSetupMember($elsewhereTenant);

        $this->postJson(route('noerd.users.action', ['modelId' => $elsewhere->id, 'action' => 'login_as_user']))
            ->assertOk()
            ->assertJsonPath('redirect', route('noerd.apps', absolute: false));

        expect(NoerdAuth::id())->toBe($elsewhere->id)
            ->and(ImpersonationService::pinnedTenantId())->toBe($elsewhereTenant->id);
    });

    it('refuses an account outside the administered tenants', function (): void {
        $foreign = zzSetupMember(NoerdTenant::factory()->create());

        $this->post(route('noerd.users.action', ['modelId' => $foreign->id, 'action' => 'login_as_user']))->assertNotFound();

        expect(NoerdAuth::id())->toBe($this->admin->id);
    });

    it('is offered on the screen alone', function (): void {
        $names = fn(string $channel): array => array_map(
            fn(ResourceAction $action): string => $action->name,
            app(ResourceGateway::class)->actions('noerd_user', new ResourceContext($this->tenant->id, $channel, user: $this->admin)),
        );

        expect($names(ResourceContext::SCREEN))->toContain('login_as_user')
            ->and($names(ResourceContext::API))->not->toContain('login_as_user')
            ->and($names(ResourceContext::MCP))->not->toContain('login_as_user');
    });

    it('refuses to end an impersonation that is not running', function (): void {
        $this->post(route('noerd.impersonation.stop'))->assertForbidden();
    });
});

describe('the password', function (): void {
    it('is refused', function (Closure $target): void {
        $user = $target->call($this);

        $this->get(route('noerd.users.password', ['modelId' => $user->id]))->assertForbidden();
        $this->put(route('noerd.users.password.update', ['modelId' => $user->id]), ['password' => 'Sup3r-Secret-Pw!', 'password_confirmation' => 'Sup3r-Secret-Pw!'])->assertForbidden();

        expect(Hash::check('Sup3r-Secret-Pw!', $user->fresh()->password))->toBeFalse();
    })->with([
        'a tenant admin, for a member' => [fn(): NoerdUser => zzSetupMember($this->tenant)],
        'a tenant admin, for the own account' => [fn(): NoerdUser => $this->admin],
        'a super admin, for the own account' => [function (): NoerdUser {
            $this->admin->forceFill(['super_admin' => true])->save();

            return $this->admin;
        }],
        'a super admin, while password logins are off' => [function (): NoerdUser {
            config(['noerd.features.password_login' => false]);
            $this->admin->forceFill(['super_admin' => true])->save();

            return zzSetupMember($this->tenant);
        }],
        'an administrator signed in as the person' => [function (): NoerdUser {
            $member = zzSetupMember($this->tenant, [], Profile::Admin);
            ImpersonationService::start($member);

            return $member;
        }],
    ]);

    it('shows a super admin the name the person signs in with', function (bool $usernames, string $label): void {
        config(['noerd.features.username_login' => $usernames]);
        $this->actingAs(NoerdUser::factory()->superAdmin()->adminUser()->create());

        $this->get(route('noerd.users.password', ['modelId' => $this->admin->id]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/setup/UserPassword')
                ->where('user.name', 'Tina Tenant')
                ->where('user.loginLabel', $label)
                ->missing('suggestion'));
    })->with(['by e-mail address' => [false, 'Email'], 'by username' => [true, 'Username']]);

    it('is suggested on demand and stored only by saving', function (): void {
        $this->actingAs(NoerdUser::factory()->superAdmin()->adminUser()->create());

        $suggestion = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'noerd/setup/UserPassword', 'X-Inertia-Partial-Data' => 'suggestion'])
            ->get(route('noerd.users.password', ['modelId' => $this->admin->id]))
            ->assertOk()
            ->json('props.suggestion');

        expect(mb_strlen($suggestion))->toBe(16)
            ->and($this->admin->fresh()->password)->toBe($this->admin->password);
    });

    it('is stored once a super admin confirmed it, and ends the remembered sign-ins', function (): void {
        $this->actingAs(NoerdUser::factory()->superAdmin()->adminUser()->create());
        $member = zzSetupMember($this->tenant, ['remember_token' => 'old-token']);

        $this->put(route('noerd.users.password.update', ['modelId' => $member->id]), ['password' => 'Sup3r-Secret-Pw!', 'password_confirmation' => 'different'])
            ->assertSessionHasErrors('password');

        $this->withHeaders(TestCase::FRAME_VISIT)
            ->put(route('noerd.users.password.update', ['modelId' => $member->id]), ['password' => 'Sup3r-Secret-Pw!', 'password_confirmation' => 'Sup3r-Secret-Pw!'])
            ->assertOk()
            ->assertJsonPath('flash.message', __('Password saved'))
            ->assertJsonPath('close', true);

        expect(Hash::check('Sup3r-Secret-Pw!', $member->fresh()->password))->toBeTrue()
            ->and($member->fresh()->remember_token)->not->toBe('old-token');
    });
});

describe('deleting an account', function (): void {
    it('is refused to a tenant admin', function (): void {
        $member = zzSetupMember($this->tenant);

        $this->get(route('noerd.users.account.delete', ['modelId' => $member->id]))->assertForbidden();
        $this->delete(route('noerd.users.account.destroy', ['modelId' => $member->id]))->assertForbidden();

        expect($member->fresh())->not->toBeNull();
    });

    it('removes the account with every membership', function (): void {
        $super = NoerdUser::factory()->superAdmin()->adminUser()->create();
        $this->actingAs($super);
        $member = zzSetupMember($this->tenant);

        $this->get(route('noerd.users.account.delete', ['modelId' => $member->id]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page->component('noerd/setup/UserDelete')->has('tenants', 1));

        $this->delete(route('noerd.users.account.destroy', ['modelId' => $member->id]))->assertRedirect(route('noerd.users.index', absolute: false));

        expect(NoerdUser::find($member->id))->toBeNull();
    });

    it('names the sign-in name by what it is', function (bool $usernames, string $label, string $name): void {
        config(['noerd.features.username_login' => $usernames]);
        $this->actingAs(NoerdUser::factory()->superAdmin()->adminUser()->create());
        $member = zzSetupMember($this->tenant);
        $member->update(['email' => 'nora@example.com', 'username' => 'nora']);

        $this->get(route('noerd.users.account.delete', ['modelId' => $member->id]))
            ->assertInertia(fn(AssertableInertia $page) => $page->where('user.loginLabel', __($label))->where('user.loginName', $name));
    })->with([[true, 'Username', 'nora'], [false, 'Email', 'nora@example.com']]);

    it('is refused for the own account and for another super admin', function (): void {
        $super = NoerdUser::factory()->superAdmin()->adminUser()->create();
        $this->actingAs($super);
        $other = NoerdUser::factory()->superAdmin()->create();

        $this->delete(route('noerd.users.account.destroy', ['modelId' => $super->id]))->assertForbidden();
        $this->delete(route('noerd.users.account.destroy', ['modelId' => $other->id]))->assertForbidden();

        expect(NoerdUser::whereKey([$super->id, $other->id])->count())->toBe(2);
    });
});
