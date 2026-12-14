<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The "forgot password" email. Sent to a bare address (Notification::route)
 * rather than a model, because one address can back several accounts.
 */
class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $email,
        public string $token,
        public int $expiresMinutes,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function resetUrl(): string
    {
        return rtrim(config('app.url'), '/').'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $this->email,
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset your '.config('app.name').' password')
            ->greeting('Hello,')
            ->line('We received a request to reset the password for this email address.')
            ->action('Reset password', $this->resetUrl())
            ->line("This link expires in {$this->expiresMinutes} minutes.")
            ->line('If you did not ask for a password reset, you can ignore this email — nothing will change.');
    }
}
