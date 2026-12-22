<?php

declare(strict_types=1);

namespace Noerd\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Noerd\Helpers\NoerdAuth;

/**
 * Builds the reset link from noerd's own route and ignores a host's ResetPassword::createUrlUsing() callback.
 */
class NoerdResetPassword extends ResetPassword
{
    protected function resetUrl(mixed $notifiable): string
    {
        return url(route('noerd.password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));
    }

    /**
     * The link expires with noerd's own broker, never the host's default one.
     *
     * @param  string  $url
     */
    protected function buildMailMessage($url): MailMessage
    {
        return (new MailMessage())
            ->subject(__('Reset your password'))
            ->line(__('You are receiving this email because we received a password reset request for your account.'))
            ->action(__('Reset Password'), $url)
            ->line(__('This password reset link will expire in :count minutes.', ['count' => config('auth.passwords.' . NoerdAuth::brokerName() . '.expire')]))
            ->line(__('If you did not request a password reset, no further action is required.'));
    }
}
