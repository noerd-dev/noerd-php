<?php

declare(strict_types=1);

namespace Noerd\Enums;

use Illuminate\Routing\Route;

/**
 * Why a route that writes belongs to no channel of a resource.
 */
enum OutsideChannels: string
{
    /** The person's own account: sign-in, password, profile, own settings, own connections. */
    case Account = 'account';

    /** The administration of the tenant and the installation: memberships, apps, permissions, layouts, definitions. */
    case Administration = 'administration';

    /** The shell around the pages: the selected app, tenant and language, temporary uploads, the bell. */
    case Shell = 'shell';

    /** The API of an app of its own (a mobile app, a portal). */
    case AppApi = 'app-api';

    /** A call of another system (a webhook, an OAuth callback). */
    case Webhook = 'webhook';

    public const METADATA = 'noerd_outside_channels';

    /**
     * The reason the route names; a page of the profile area is the person's own account by itself.
     */
    public static function of(Route $route): ?self
    {
        $value = $route->getMetadata(self::METADATA);

        if (is_string($value)) {
            return self::tryFrom($value);
        }

        return in_array('noerd.profile', array_map('strval', $route->gatherMiddleware()), true) ? self::Account : null;
    }

    /**
     * @return array<string, string>
     */
    public function metadata(): array
    {
        return [self::METADATA => $this->value];
    }

    public function label(): string
    {
        return match ($this) {
            self::Account => 'Own account',
            self::Administration => 'Administration',
            self::Shell => 'Shell',
            self::AppApi => 'App API',
            self::Webhook => 'Webhook',
        };
    }
}
