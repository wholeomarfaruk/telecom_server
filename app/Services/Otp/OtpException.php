<?php

namespace App\Services\Otp;

use RuntimeException;

/** A code could not be issued. The message is safe to show to the user. */
class OtpException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($message);
    }

    public static function cooldown(int $seconds): self
    {
        return new self("Please wait {$seconds} seconds before requesting another code.", 'cooldown', $seconds);
    }

    public static function tooMany(int $seconds): self
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return new self("Too many codes requested. Try again in {$minutes} minute(s).", 'rate_limited', $seconds);
    }

    public static function unavailable(string $channel): self
    {
        return new self($channel === 'sms'
            ? 'SMS codes are not available for this account (no phone number, or SMS is not configured).'
            : 'Email codes are not available right now.', 'unavailable');
    }

    public static function sendFailed(string $channel): self
    {
        return new self("We couldn't send the code by {$channel}. Please try again or use another method.", 'send_failed');
    }
}
