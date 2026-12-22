<?php

declare(strict_types=1);

namespace Noerd\Resources;

use NoDiscard;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdUser;

/**
 * Who asks the gateway and from where. There is no system user: a context without a person is refused.
 */
final readonly class ResourceContext
{
    public const SCREEN = 'screen';

    public const API = 'api';

    public const MCP = 'mcp';

    public const AGENT = 'agent';

    /**
     * @param  array<string, mixed>|null  $layout
     * @param  array<string, mixed>|null  $list
     */
    public function __construct(
        public int $tenantId,
        public string $channel = self::SCREEN,
        public ?array $layout = null,
        public ?NoerdUser $user = null,
        public ?array $list = null,
        public ?string $origin = null,
    ) {}

    /**
     * A screen; without a layout the form of its YAML counts.
     *
     * @param  array<string, mixed>|null  $layout
     */
    public static function screen(?array $layout = null): self
    {
        return new self(TenantHelper::requireTenantId(), self::SCREEN, layout: $layout, user: NoerdAuth::user());
    }

    /**
     * @param  array<string, mixed>  $list
     */
    public static function screenList(array $list): self
    {
        return new self(TenantHelper::requireTenantId(), self::SCREEN, layout: [], user: NoerdAuth::user(), list: $list);
    }

    /**
     * Whether actions, dialogs, lookups and the tools of custom pages exist on the channel; the REST API serves records only.
     */
    public static function runsSteps(string $channel): bool
    {
        return $channel !== self::API;
    }

    public static function api(): self
    {
        return new self(TenantHelper::requireTenantId(), self::API, user: NoerdAuth::user());
    }

    public static function mcp(): self
    {
        return new self(TenantHelper::requireTenantId(), self::MCP, user: NoerdAuth::user());
    }

    public static function agent(int $tenantId, NoerdUser $user): self
    {
        return new self($tenantId, self::AGENT, user: $user);
    }

    #[NoDiscard]
    public function as(NoerdUser $user): self
    {
        return clone($this, ['user' => $user]);
    }

    /**
     * A call inside code that a screen already opened on its channel (a tool of a custom page): the
     * person, the tenant and the permissions hold, the channels of the resource's screens do not.
     */
    #[NoDiscard]
    public function nested(): self
    {
        return clone($this, ['channel' => self::SCREEN, 'layout' => null, 'list' => null, 'origin' => $this->origin ?? $this->channel]);
    }

    /**
     * Whether a program or an assistant asks: it is told what it got wrong, where a screen leaves an outdated link standing.
     */
    public function isMachine(): bool
    {
        return $this->channel !== self::SCREEN;
    }

    public function isNested(): bool
    {
        return $this->origin !== null;
    }

    /**
     * Whether the person holds the named action a step or tool requires.
     */
    public function mayPerform(?string $action): bool
    {
        return $action === null || ($this->user !== null && AccessHelper::canPerformActionAs($this->user, $this->tenantId, $action));
    }
}
