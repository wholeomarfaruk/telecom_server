<?php

namespace App\Enums\Profile;

enum Status: string
{
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
    case BLOCKED = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Active',
            self::INACTIVE => 'Inactive',
            self::BLOCKED => 'Blocked',
        };
    }

    /** Tailwind classes for the status badge. */
    public function badgeClasses(): string
    {
        return match ($this) {
            self::ACTIVE => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::INACTIVE => 'bg-gray-100 text-gray-600 ring-gray-500/20',
            self::BLOCKED => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
