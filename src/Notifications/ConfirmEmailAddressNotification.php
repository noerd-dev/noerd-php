<?php

declare(strict_types=1);

namespace Noerd\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Noerd\Models\NoerdUser;

/**
 * Sent to a new address, which counts for the account only once its link is opened there.
 */
class ConfirmEmailAddressNotification extends Notification
{
    public const int EXPIRES_IN_MINUTES = 60;

    public function __construct(public NoerdUser $user, public string $newAddress) {}

    /**
     * Ties a link to the address it replaces, so every older link ends with a change.
     */
    public static function fingerprint(NoerdUser $user): string
    {
        return hash('sha256', (string) $user->email);
    }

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
            ->subject(__('Confirm your new email address'))
            ->line(__('An account of :app wants to use this email address.', ['app' => (string) config('app.name')]))
            ->action(__('Confirm Email Address'), $this->url())
            ->line(__('This link expires in :count minutes and works only while you are signed in to that account.', ['count' => self::EXPIRES_IN_MINUTES]))
            ->line(__('If you did not ask for this change, no further action is required.'));
    }

    public function url(): string
    {
        return url(URL::temporarySignedRoute('noerd.profile.email.confirm', now()->addMinutes(self::EXPIRES_IN_MINUTES), [
            'account' => $this->user->getKey(),
            'address' => $this->newAddress,
            'replaces' => self::fingerprint($this->user),
        ], absolute: false));
    }
}
