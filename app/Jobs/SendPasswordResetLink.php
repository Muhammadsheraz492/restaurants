<?php

namespace App\Jobs;

use App\Http\Controllers\Api\PasswordResetController;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Mails a password reset link when the address belongs to an active account.
 *
 * SEC-007: this runs on the queue for EVERY forgot-password request, known
 * address or not, so the request itself does the same work either way and its
 * response time no longer tells an attacker which emails are registered.
 */
class SendPasswordResetLink implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $email) {}

    public function handle(): void
    {
        // Silently drop repeat requests — the person already has a link.
        $key = 'password-reset:'.$this->email;
        if (RateLimiter::tooManyAttempts($key, PasswordResetController::MAX_REQUESTS)) {
            return;
        }

        if (! PasswordResetController::accountsFor($this->email)) {
            return;
        }

        RateLimiter::hit($key, 3600);

        $token = Str::random(64);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $this->email],
            ['token' => Hash::make($token), 'created_at' => now()],
        );

        Notification::route('mail', $this->email)
            ->notify(new ResetPasswordNotification($this->email, $token, PasswordResetController::EXPIRES_MINUTES));
    }
}
