@php
    $siteName = \App\Models\Setting::get('site_name', config('app.name'), 'general');
    // Coloured header: the white logo first; a coloured one gets a white plate so it can be read.
    $logoWhiteUrl = site_logo('site_logo_white');
    $logoUrl = $logoWhiteUrl ?? site_logo('site_logo', 'site_logo_symbol');
    $user = auth()->user();
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $siteName }}</title>
    <x-site-favicon />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="min-h-dvh bg-gray-100 antialiased">
    {{-- In full screen the menu button is hidden (customers use this tablet);
         staff open the menu by tapping the logo 5 times quickly. --}}
    <header class="sticky top-0 z-30 bg-gradient-to-r from-indigo-700 to-violet-700 text-white shadow-md"
        x-data="{
            open: false,
            full: !!document.fullscreenElement,
            taps: 0, timer: null,
            tap() {
                clearTimeout(this.timer);
                if (++this.taps >= 5) { this.taps = 0; setTimeout(() => this.open = true, 50); return; }
                this.timer = setTimeout(() => this.taps = 0, 2000);
            },
        }"
        @fullscreenchange.document="full = !!document.fullscreenElement; open = false"
        @keydown.escape.window="open = false">
        <div class="max-w-3xl mx-auto flex items-center justify-between gap-3 px-4 h-16">
            <div @click="tap()" class="flex items-center gap-3 min-w-0 select-none cursor-default">
                @if ($logoUrl)
                    <img src="{{ $logoUrl }}" alt="{{ $siteName }}" class="h-9 w-auto max-w-[8rem] object-contain {{ $logoWhiteUrl ? '' : 'rounded-lg bg-white px-1.5 py-0.5' }}" draggable="false">
                @else
                    <span class="w-9 h-9 rounded-xl bg-white/20 text-white flex items-center justify-center text-base font-bold">{{ mb_strtoupper(mb_substr($siteName, 0, 1)) }}</span>
                @endif
                <span class="text-lg font-semibold truncate">{{ $siteName }}</span>
            </div>

            {{-- Hamburger menu --}}
            <div class="relative">
                <button type="button" x-show="!full" @click="open = !open" :aria-expanded="open" aria-label="Menu"
                    class="w-11 h-11 inline-flex items-center justify-center rounded-xl text-white/90 hover:bg-white/15">
                    <i class="bx text-2xl" :class="open ? 'bx-x' : 'bx-menu'"></i>
                </button>
                <div x-cloak x-show="open" x-transition.origin.top.right @click.outside="open = false"
                    class="absolute right-0 mt-2 w-64 rounded-2xl bg-white text-gray-900 shadow-xl border border-gray-100 overflow-hidden">
                    <div class="flex items-center gap-3 px-4 py-3 border-b border-gray-100">
                        @if ($logoUrl)
                            <img src="{{ $logoUrl }}" alt="" class="w-10 h-10 object-contain shrink-0">
                        @else
                            <span class="w-10 h-10 rounded-lg bg-indigo-600 text-white flex items-center justify-center font-bold shrink-0">{{ mb_strtoupper(mb_substr($siteName, 0, 1)) }}</span>
                        @endif
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-gray-900 truncate">{{ $siteName }}</span>
                            <span class="block text-xs text-gray-400 truncate">{{ $user?->name }}</span>
                        </span>
                    </div>
                    <nav class="py-1 text-sm">
                        <a href="{{ url('/') }}" @click="open = false" class="flex items-center gap-2.5 px-4 py-2.5 text-gray-700 hover:bg-gray-50"><i class="bx bx-plus-circle text-lg text-gray-400"></i> নতুন রিকোয়েস্ট</a>
                        <a href="{{ url('/') }}#my-requests" @click="open = false" class="flex items-center gap-2.5 px-4 py-2.5 text-gray-700 hover:bg-gray-50"><i class="bx bx-list-ul text-lg text-gray-400"></i> আজকের রিকোয়েস্ট</a>
                        <button type="button" @click="open = false; document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.()"
                            class="w-full flex items-center gap-2.5 px-4 py-2.5 text-gray-700 hover:bg-gray-50"><i class="bx text-lg text-gray-400" :class="full ? 'bx-exit-fullscreen' : 'bx-fullscreen'"></i> <span x-text="full ? 'ফুল স্ক্রিন বন্ধ' : 'ফুল স্ক্রিন'"></span></button>
                    </nav>
                    <button type="button" @click="open = false; $dispatch('kiosk-logout')"
                        class="w-full flex items-center gap-2.5 px-4 py-2.5 text-sm text-red-500 hover:bg-red-50 border-t border-gray-100"><i class="bx bx-lock-alt text-lg"></i> লগআউট (দোকান)</button>
                </div>
            </div>
        </div>
    </header>
    <main class="max-w-3xl mx-auto px-4 py-6">
        {{ $slot }}
    </main>
    @livewireScripts
    <x-device-fingerprint-script />
</body>
</html>
