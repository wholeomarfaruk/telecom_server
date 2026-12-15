<?php

namespace App\Enums\Profile;

use Illuminate\Validation\Rule;

/**
 * Input types available to the per-profile-type custom field builder.
 */
enum FieldType: string
{
    case TEXT = 'text';
    case TEXTAREA = 'textarea';
    case NUMBER = 'number';
    case EMAIL = 'email';
    case DATE = 'date';
    case SELECT = 'select';
    case CHECKBOX = 'checkbox';

    public function label(): string
    {
        return match ($this) {
            self::TEXT => 'Text',
            self::TEXTAREA => 'Long text',
            self::NUMBER => 'Number',
            self::EMAIL => 'Email',
            self::DATE => 'Date',
            self::SELECT => 'Dropdown',
            self::CHECKBOX => 'Yes / No',
        };
    }

    /** Laravel validation rules for a value of this type (excluding required/nullable). */
    public function rules(array $options = []): array
    {
        return match ($this) {
            self::TEXT => ['string', 'max:255'],
            self::TEXTAREA => ['string', 'max:5000'],
            self::NUMBER => ['numeric'],
            self::EMAIL => ['email', 'max:255'],
            self::DATE => ['date'],
            self::SELECT => ['string', Rule::in($options)],
            self::CHECKBOX => ['boolean'],
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
