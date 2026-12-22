<?php

declare(strict_types=1);

namespace Noerd\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the previous address, so the owner learns of a change they did not make.
 */
class EmailAddressChangedNotification extends Notification
{
    public function __construct(public string $newAddress) {}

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
            ->subject(__('Your email address was changed'))
            ->line(__('The email address of your account was changed to :address.', ['address' => $this->newAddress]))
            ->line(__('If you did not make this change, contact your administrator at once.'));
    }
}
