<?php

namespace App\Enums\Profile;

enum Kind: string
{
    case INDIVIDUAL = 'individual';
    case ORGANIZATION = 'organization';

    public function label(): string
    {
        return match ($this) {
            self::INDIVIDUAL => 'Individual',
            self::ORGANIZATION => 'Organization',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
