<?php

namespace App\Support;

/**
 * Icon + colour presets for profile types. Icons are Boxicons names
 * (rendered as `bx bx-{icon}`); colours map to full Tailwind class strings
 * so the compiler can see them.
 */
class ProfileTypeAppearance
{
    public const ICONS = [
        'user', 'user-pin', 'group', 'id-card', 'shopping-bag', 'store', 'briefcase',
        'package', 'crown', 'building', 'buildings', 'home-alt', 'wrench', 'star',
        'heart', 'first-aid', 'clinic', 'book-open', 'donate-heart',
    ];

    public const COLORS = [
        'indigo' => ['badge' => 'bg-indigo-50 text-indigo-700 ring-indigo-600/20', 'icon' => 'bg-indigo-100 text-indigo-600', 'dot' => 'bg-indigo-500'],
        'emerald' => ['badge' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20', 'icon' => 'bg-emerald-100 text-emerald-600', 'dot' => 'bg-emerald-500'],
        'amber' => ['badge' => 'bg-amber-50 text-amber-700 ring-amber-600/20', 'icon' => 'bg-amber-100 text-amber-600', 'dot' => 'bg-amber-500'],
        'violet' => ['badge' => 'bg-violet-50 text-violet-700 ring-violet-600/20', 'icon' => 'bg-violet-100 text-violet-600', 'dot' => 'bg-violet-500'],
        'sky' => ['badge' => 'bg-sky-50 text-sky-700 ring-sky-600/20', 'icon' => 'bg-sky-100 text-sky-600', 'dot' => 'bg-sky-500'],
        'rose' => ['badge' => 'bg-rose-50 text-rose-700 ring-rose-600/20', 'icon' => 'bg-rose-100 text-rose-600', 'dot' => 'bg-rose-500'],
        'teal' => ['badge' => 'bg-teal-50 text-teal-700 ring-teal-600/20', 'icon' => 'bg-teal-100 text-teal-600', 'dot' => 'bg-teal-500'],
        'orange' => ['badge' => 'bg-orange-50 text-orange-700 ring-orange-600/20', 'icon' => 'bg-orange-100 text-orange-600', 'dot' => 'bg-orange-500'],
        'gray' => ['badge' => 'bg-gray-100 text-gray-700 ring-gray-500/20', 'icon' => 'bg-gray-100 text-gray-600', 'dot' => 'bg-gray-500'],
    ];

    public static function classes(?string $color, string $part = 'badge'): string
    {
        return (self::COLORS[$color] ?? self::COLORS['indigo'])[$part];
    }

    public static function icon(?string $icon): string
    {
        return 'bx bx-' . (in_array($icon, self::ICONS, true) ? $icon : 'user');
    }
}
