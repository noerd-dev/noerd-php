<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('creating an administrator', function (): void {
    it('creates the first tenant while the installation has none', function (): void {
        $this->artisan('noerd:admin', [
            '--name' => 'Zz Admin',
            '--email' => 'admin@example.com',
            '--password' => 'password123',
        ])->assertSuccessful();

        $tenant = NoerdTenant::query()->sole();

        expect(NoerdUser::findForLogin('admin@example.com')->adminTenants()->pluck('noerd_tenants.id')->all())->toBe([$tenant->id]);
    });

    it('makes the new user an administrator of every tenant', function (): void {
        [$first, $second] = NoerdTenant::factory()->count(2)->create()->all();

        $this->artisan('noerd:admin', [
            '--name' => 'Zz Admin',
            '--email' => 'admin@example.com',
            '--password' => 'password123',
        ])->assertSuccessful();

        $user = NoerdUser::findByEmail('admin@example.com');

        expect($user->name)->toBe('Zz Admin')
            ->and($user->adminTenants()->orderBy('noerd_tenants.id')->pluck('noerd_tenants.id')->all())->toBe([$first->id, $second->id])
            ->and($user->selected_tenant_id)->toBe($first->id)
            ->and($user->isSuperAdmin())->toBeFalse();
    });

    it('grants the super admin flag to the new user', function (): void {
        NoerdTenant::factory()->create();

        $this->artisan('noerd:admin', [
            '--name' => 'Zz Admin',
            '--email' => 'admin@example.com',
            '--password' => 'password123',
            '--super-admin' => true,
        ])->assertSuccessful();

        $user = NoerdUser::findByEmail('admin@example.com');

        expect($user->isSuperAdmin())->toBeTrue()
            ->and($user->isAdminOfAnyTenant())->toBeTrue();
    });

    it('refuses invalid options with the reason', function (string $email, string $password, string $error): void {
        NoerdTenant::factory()->create();
        NoerdUser::factory()->create(['email' => 'zz-taken@example.com']);

        $this->artisan('noerd:admin', ['--name' => 'Zz Refused', '--email' => $email, '--password' => $password])
            ->expectsOutput($error)
            ->assertFailed();

        expect(NoerdUser::query()->where('name', 'Zz Refused')->exists())->toBeFalse();
    })->with([
        'no e-mail address' => ['no address', 'password123', 'Please enter a valid email address.'],
        'a taken address' => ['zz-taken@example.com', 'password123', 'A user with this email already exists.'],
        'a short password' => ['zz-new@example.com', 'short', 'Password must be at least 8 characters.'],
    ]);

    it('asks for the account when no options are passed', function (string $email, string $password, bool $created): void {
        NoerdTenant::factory()->create();
        NoerdUser::factory()->create(['email' => 'zz-taken@example.com']);

        $command = $this->artisan('noerd:admin')
            ->expectsQuestion('What is the user\'s name?', 'Zz Asked')
            ->expectsQuestion('What is the user\'s email?', $email);

        if ($password !== '') {
            $command->expectsQuestion('Enter a password (minimum 8 characters)', $password);
        }

        $created ? $command->assertSuccessful()->run() : $command->assertFailed()->run();

        expect(NoerdUser::query()->where('name', 'Zz Asked')->first()?->isAdminOfAnyTenant() ?? false)->toBe($created);
    })->with([
        'a valid account' => ['zz-asked@example.com', 'password123', true],
        'no e-mail address' => ['no address', '', false],
        'a taken address' => ['zz-taken@example.com', '', false],
        'a short password' => ['zz-asked@example.com', 'short', false],
    ]);
});

describe('promoting a user', function (): void {
    it('promotes a user addressed by e-mail', function (): void {
        $user = NoerdUser::factory()->withExampleTenant()->create(['email' => 'promote-me@example.com']);

        $this->artisan('noerd:admin', ['user' => 'promote-me@example.com'])->assertSuccessful();

        expect($user->fresh()->isAdminOfAnyTenant())->toBeTrue();
    });

    it('makes the user an administrator of each of their tenants', function (): void {
        $user = NoerdUser::factory()->create();
        [$administered, $used] = NoerdTenant::factory()->count(2)->create()->all();
        $user->tenants()->attach($administered->id, ['profile_key' => Profile::Admin->value]);
        $user->tenants()->attach($used->id, ['profile_key' => Profile::User->value]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id])->assertSuccessful();

        $user->refresh();

        expect($user->isAdmin($administered->id))->toBeTrue()
            ->and($user->isAdmin($used->id))->toBeTrue();
    });

    it('selects one of the tenants of the user and leaves every other tenant alone', function (): void {
        $foreign = NoerdTenant::factory()->create();
        $own = NoerdTenant::factory()->create();
        $user = NoerdUser::factory()->create(['selected_tenant_id' => null]);
        $user->tenants()->attach($own->id, ['profile_key' => Profile::User->value]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id])->assertSuccessful();

        $user->refresh();

        expect($user->selected_tenant_id)->toBe($own->id)
            ->and($user->isAdmin($own->id))->toBeTrue()
            ->and($user->isAdmin($foreign->id))->toBeFalse();
    });

    it('selects a tenant for a user who is an administrator already', function (): void {
        $user = NoerdUser::factory()->adminUser()->create();
        $user->forceFill(['selected_tenant_id' => null])->save();

        $this->artisan('noerd:admin', ['user' => (string) $user->id])
            ->expectsOutputToContain('already an admin')
            ->assertSuccessful();

        expect($user->fresh()->selected_tenant_id)->toBe($user->tenants()->sole()->id);
    });

    it('refuses an unknown user', function (string $identifier, array $options): void {
        $this->artisan('noerd:admin', ['user' => $identifier, ...$options])
            ->expectsOutput("User '{$identifier}' not found.")
            ->assertFailed();
    })->with([
        'unknown e-mail' => ['nobody@example.com', []],
        'unknown id' => ['99999', []],
        'on a revoke' => ['nobody@example.com', ['--revoke-super-admin' => true]],
    ]);
});

describe('the super admin flag', function (): void {
    it('grants the flag', function (): void {
        $user = NoerdUser::factory()->create(['super_admin' => false]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id, '--super-admin' => true])
            ->expectsOutput("User '{$user->name}' ({$user->email}) is now a super admin.")
            ->assertSuccessful();

        expect($user->fresh()->isSuperAdmin())->toBeTrue();
    });

    it('reports a grant to a super admin', function (): void {
        $user = NoerdUser::factory()->create(['super_admin' => true]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id, '--super-admin' => true])
            ->expectsOutput("User '{$user->name}' ({$user->email}) already is a super admin.")
            ->assertSuccessful();

        expect($user->fresh()->isSuperAdmin())->toBeTrue();
    });

    it('revokes the flag while another super admin remains', function (): void {
        NoerdUser::factory()->create(['super_admin' => true]);
        $user = NoerdUser::factory()->create(['super_admin' => true]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id, '--revoke-super-admin' => true])
            ->expectsOutput("User '{$user->name}' ({$user->email}) is no longer a super admin.")
            ->assertSuccessful();

        expect($user->fresh()->isSuperAdmin())->toBeFalse();
    });

    it('refuses to revoke the last super admin without --force', function (): void {
        $user = NoerdUser::factory()->create(['super_admin' => true]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id, '--revoke-super-admin' => true])
            ->expectsOutput("User '{$user->name}' ({$user->email}) is the last super admin of this installation. Pass --force to revoke anyway.")
            ->assertFailed();

        expect($user->fresh()->isSuperAdmin())->toBeTrue();
    });

    it('revokes the last super admin with --force', function (): void {
        $user = NoerdUser::factory()->create(['super_admin' => true]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id, '--revoke-super-admin' => true, '--force' => true])
            ->assertSuccessful();

        expect($user->fresh()->isSuperAdmin())->toBeFalse();
    });

    it('reports a revoke on a user who is no super admin', function (): void {
        $user = NoerdUser::factory()->create(['super_admin' => false]);

        $this->artisan('noerd:admin', ['user' => (string) $user->id, '--revoke-super-admin' => true])
            ->expectsOutput("User '{$user->name}' ({$user->email}) is not a super admin.")
            ->assertSuccessful();
    });

    it('refuses to grant and revoke in one call', function (): void {
        $user = NoerdUser::factory()->superAdmin()->create();

        $this->artisan('noerd:admin', ['user' => (string) $user->id, '--super-admin' => true, '--revoke-super-admin' => true, '--force' => true])
            ->expectsOutputToContain('not both')
            ->assertFailed()
            ->run();

        expect($user->refresh()->isSuperAdmin())->toBeTrue();
    });

    it('refuses a revoke that names no user', function (): void {
        $this->artisan('noerd:admin', ['--revoke-super-admin' => true])
            ->expectsOutput('Name the user whose super admin flag is withdrawn.')
            ->assertFailed();
    });
});
