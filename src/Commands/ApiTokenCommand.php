<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Commands\Concerns\AsksForTenants;
use Noerd\Commands\Concerns\ResolvesNoerdUser;
use Noerd\Helpers\TenantSelection;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Api\MembershipTokens;

/**
 * Issues or revokes the REST token of a membership; only its hash is stored.
 */
final class ApiTokenCommand extends Command
{
    use AsksForTenants;
    use ResolvesNoerdUser;

    protected $signature = 'noerd:api-token
                            {user : The id, email or username of the person}
                            {--tenant= : The tenant the token acts in — its id or its name (needed only while there are several)}
                            {--revoke : Revoke the token of the membership instead}';

    protected $description = 'Issue or revoke the REST token of a person in one tenant';

    public function handle(): int
    {
        $identifier = (string) $this->argument('user');
        $user = $this->resolveNoerdUser($identifier);

        if (! $user instanceof NoerdUser) {
            $this->error("No user [{$identifier}].");

            return self::FAILURE;
        }

        $tenant = $this->tenant();

        if (! $tenant instanceof NoerdTenant) {
            return self::FAILURE;
        }

        $token = $this->option('revoke') ? null : MembershipTokens::issue($user, $tenant->id);

        if ($token === null && ! ($this->option('revoke') && MembershipTokens::revoke($user, $tenant->id))) {
            $this->error("The user is no member of the tenant {$tenant->name} [{$tenant->id}].");

            return self::FAILURE;
        }

        if ($token === null) {
            $this->info('The token was revoked.');

            return self::SUCCESS;
        }

        $this->info('The token of the membership (shown once; a former token stopped working):');
        $this->line($token);

        return self::SUCCESS;
    }

    private function tenant(): ?NoerdTenant
    {
        $option = mb_trim((string) $this->option('tenant'));

        if ($option !== '') {
            return $this->findTenant($option);
        }

        $only = TenantSelection::only();

        if ($only !== null || $this->input->isInteractive()) {
            return $only ?? $this->selectTenant('Which tenant does the token act in?');
        }

        $this->error('Non-interactive run: pass --tenant (an id or a name).');

        return null;
    }
}
