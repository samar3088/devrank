<?php

namespace App\Services;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class PasswordResetService
{
    public const LINK_SENT_MESSAGE = 'If that email is registered, we have sent a password reset link to it.';

    /**
     * Send password reset link
     */
    public function sendResetLink(string $email): array
    {
        Password::sendResetLink(['email' => $email]);

        // Same answer whether or not the email is registered (or was just sent
        // a link), so the form can't be used to find out who has an account.
        return [
            'success' => true,
            'message' => self::LINK_SENT_MESSAGE,
        ];
    }

    /**
     * Reset password with token
     */
    public function resetPassword(array $data): array
    {
        $status = Password::reset($data, function ($user, $password) {
            // New remember token: "remember me" cookies on other devices stop working.
            // Open sessions elsewhere are signed out by AuthenticateSession, which
            // notices the password hash changed.
            $user->forceFill([
                'password' => bcrypt($password),
                'remember_token' => Str::random(60),
            ])->save();

            event(new PasswordReset($user));
        });

        if ($status === Password::PASSWORD_RESET) {
            return [
                'success' => true,
                'message' => 'Your password has been reset successfully.',
            ];
        }

        return [
            'success' => false,
            'message' => $this->getErrorMessage($status),
        ];
    }

    /**
     * Get user-friendly error message
     */
    private function getErrorMessage(string $status): string
    {
        return match ($status) {
            // Same message for an unknown email and a bad token, so this form
            // can't be used to find out who has an account either.
            Password::INVALID_USER, Password::INVALID_TOKEN => 'This password reset link is invalid or has expired.',
            Password::RESET_THROTTLED => 'Please wait before requesting another reset link.',
            default => 'Something went wrong. Please try again.',
        };
    }
}