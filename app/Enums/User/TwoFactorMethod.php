<?php

namespace App\Enums\User;

enum TwoFactorMethod: string
{
    case TOTP = 'totp';
    case EMAIL = 'email';
    case SMS = 'sms';

    public function label(): string
    {
        return match ($this) {
            self::TOTP => 'Authenticator app',
            self::EMAIL => 'Email code',
            self::SMS => 'SMS code',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::TOTP => 'Google Authenticator, Microsoft Authenticator, 1Password… Works offline. Most secure.',
            self::EMAIL => 'A one-time code is emailed to you each time you sign in.',
            self::SMS => 'A one-time code is texted to your phone each time you sign in.',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::TOTP => 'bx-mobile-alt',
            self::EMAIL => 'bx-envelope',
            self::SMS => 'bx-message-rounded-dots',
        };
    }

    /** Email / SMS are delivered codes; TOTP is generated on the device. */
    public function isDelivered(): bool
    {
        return $this !== self::TOTP;
    }
}
