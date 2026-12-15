<?php

namespace App\Services\Transactions;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Staff "action PIN" — asked before anything that moves money (send a
 * request, settle a cash out, mark due paid, cancel, resolve by hand).
 * Separate from the login password; 4–6 digits, stored hashed; 5 wrong
 * tries lock it for a minute.
 */
class ActionPin
{
    public const MAX_TRIES = 5;

    public function isSet(User $user): bool
    {
        return filled($user->action_pin);
    }

    public function set(User $user, string $pin): void
    {
        if (! preg_match('/^\d{4,6}$/', $pin)) {
            throw new TransactionException('The action PIN must be 4–6 digits.');
        }

        $user->forceFill(['action_pin' => Hash::make($pin)])->save();
    }

    /** @throws TransactionException when missing, wrong or locked */
    public function verify(User $user, ?string $pin): void
    {
        if (! $this->isSet($user)) {
            throw new TransactionException('Set your action PIN first.');
        }

        $key = 'action-pin:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_TRIES)) {
            throw new TransactionException('Too many wrong PINs. Try again in ' . RateLimiter::availableIn($key) . ' seconds.');
        }

        if (! is_string($pin) || ! Hash::check($pin, $user->action_pin)) {
            RateLimiter::hit($key, 60);
            throw new TransactionException('Wrong action PIN.');
        }

        RateLimiter::clear($key);
    }
}
