{{-- Signed-out page in the same look as the login page (forgot / reset / confirm password). --}}
@props(['title', 'subtitle' => null])
@php
    $siteName  = \App\Models\Setting::get('site_name', config('app.name'), 'general');
    $logoWhite = \App\Models\Setting::get('site_logo_white', null, 'general');
    $logoUrl   = $logoWhite ? file_path($logoWhite) : null;
@endphp
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title }} — {{ $siteName }}</title>
    @vite(['resources/sass/admin.scss', 'resources/css/admin.css', 'resources/js/admin.js'])
</head>

<body class="antialiased min-h-screen bg-gray-100 flex items-center justify-center p-4">
    <div class="w-full max-w-sm">
        <div class="flex flex-col items-center mb-6">
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $siteName }}" class="h-12 object-contain mb-3">
            @else
                <div class="w-12 h-12 rounded-xl bg-indigo-600 flex items-center justify-center shadow-sm mb-3">
                    <span class="text-white font-black text-lg leading-none select-none">{{ strtoupper(mb_substr($siteName, 0, 1)) }}</span>
                </div>
            @endif
            <span class="text-gray-800 font-semibold text-lg">{{ $siteName }}</span>
        </div>

        <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
            <div class="px-6 py-5 border-b border-gray-100">
                <h1 class="text-base font-semibold text-gray-900">{{ $title }}</h1>
                @if ($subtitle)
                    <p class="text-sm text-gray-500 mt-0.5">{{ $subtitle }}</p>
                @endif
            </div>
            <div class="px-6 py-5 space-y-4">
                @if ($errors->any())
                    <div class="rounded-xl bg-red-50 border border-red-100 px-4 py-3 text-sm text-red-600 space-y-1">
                        @foreach ($errors->all() as $error)
                            <p>{{ $error }}</p>
                        @endforeach
                    </div>
                @endif
                @session('status')
                    <div class="rounded-xl bg-emerald-50 border border-emerald-100 px-4 py-3 text-sm text-emerald-700">{{ $value }}</div>
                @endsession

                {{ $slot }}
            </div>
        </div>

        <p class="text-center text-xs text-gray-400 mt-6">{{ $siteName }} &copy; {{ date('Y') }}</p>
    </div>

    @livewireScripts
</body>

</html>
