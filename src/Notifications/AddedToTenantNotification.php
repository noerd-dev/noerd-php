<?php

declare(strict_types=1);

namespace Noerd\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an existing account it was added to a tenant; the access applies at once.
 */
class AddedToTenantNotification extends Notification
{
    public function __construct(public string $tenantName, public string $addedBy) {}

    /**
     * @return list<string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject(__('You were added to :tenant', ['tenant' => $this->tenantName]))
            ->line(__(':name added you to :tenant.', ['name' => $this->addedBy, 'tenant' => $this->tenantName]))
            ->line(__('Sign in with your existing account and switch to the tenant in the top bar.'))
            ->action(__('Log in'), route('noerd.login'));
    }
}
