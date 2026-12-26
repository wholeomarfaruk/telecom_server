<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <title>Login — {{ \App\Models\Setting::get('site_name', config('app.name'), 'general') }}</title>
    @vite(['resources/sass/admin.scss', 'resources/css/admin.css', 'resources/js/admin.js'])
</head>

<body class="antialiased min-h-screen bg-gray-100 flex items-center justify-center p-4">

    @php
        $panel      = old('panel', \App\Support\AuthPanel::lastUsed('customer'));
        $siteName   = \App\Models\Setting::get('site_name', config('app.name'), 'general');
        $logoWhite  = \App\Models\Setting::get('site_logo_white', null, 'general');
        $logoUrl    = $logoWhite ? file_path($logoWhite) : null;
        $initial    = strtoupper(mb_substr($siteName, 0, 1));
    @endphp

    <div class="w-full max-w-sm">

        {{-- Branding --}}
        <div class="flex flex-col items-center mb-6">
            @if($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $siteName }}" class="h-12 object-contain mb-3">
            @else
                <div class="w-12 h-12 rounded-xl bg-indigo-600 flex items-center justify-center shadow-sm mb-3">
                    <span class="text-white font-black text-lg leading-none select-none">{{ $initial }}</span>
                </div>
            @endif
            <span class="text-gray-800 font-semibold text-lg">{{ $siteName }}</span>
        </div>

        <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
            <div class="px-6 py-5 border-b border-gray-100">
                <h1 class="text-base font-semibold text-gray-900">Login</h1>
                <p class="text-xs text-gray-400 mt-0.5">Choose your panel and sign in</p>
            </div>

            <form method="POST" action="{{ route('login') }}" class="px-6 py-5 space-y-4"
                x-data="{ panel: @js($panel) }">
                @csrf

                @if ($errors->any())
                    <div class="rounded-xl bg-red-50 border border-red-100 px-4 py-3">
                        <ul class="text-xs text-red-600 space-y-1">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @session('status')
                    <div class="rounded-xl bg-emerald-50 border border-emerald-100 px-4 py-3 text-xs text-emerald-700">
                        {{ $value }}
                    </div>
                @endsession

                {{-- Panel: the session is locked to the one chosen here
                     (Admin can't open the Customer panel and vice versa). --}}
                <div>
                    <span class="block text-sm font-medium text-gray-700 mb-1.5">Login to</span>
                    <input type="hidden" name="panel" value="{{ $panel }}" :value="panel">
                    <div class="grid grid-cols-2 gap-1 rounded-xl bg-gray-100 p-1">
                        <button type="button" @click="panel = 'customer'"
                            :class="panel === 'customer' ? 'bg-white text-indigo-700 shadow-sm' : 'text-gray-500 hover:text-gray-700'"
                            class="rounded-lg py-2 text-sm font-medium transition">Customer Panel</button>
                        <button type="button" @click="panel = 'admin'"
                            :class="panel === 'admin' ? 'bg-white text-indigo-700 shadow-sm' : 'text-gray-500 hover:text-gray-700'"
                            class="rounded-lg py-2 text-sm font-medium transition">Admin Panel</button>
                    </div>
                </div>

                <div>
                    <label for="email" class="block text-sm font-medium text-gray-700 mb-1.5">Email</label>
                    <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                </div>

                <div x-data="{ show: false }">
                    <label for="password" class="block text-sm font-medium text-gray-700 mb-1.5">Password</label>
                    <div class="relative">
                        <input id="password" type="password" :type="show ? 'text' : 'password'" name="password" required autocomplete="current-password"
                            class="w-full rounded-lg border border-gray-300 px-3 py-2.5 pr-10 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                        <button type="button" @click="show = !show"
                            :aria-label="show ? 'Hide password' : 'Show password'" :title="show ? 'Hide password' : 'Show password'"
                            class="absolute inset-y-0 right-0 flex items-center px-3 text-gray-400 hover:text-gray-600 focus:outline-none focus:text-indigo-600">
                            {{-- Eye (password hidden) --}}
                            <svg x-show="!show" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                            </svg>
                            {{-- Eye-slash (password visible) --}}
                            <svg x-show="show" x-cloak class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />
                            </svg>
                        </button>
                    </div>
                </div>

                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="remember" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                    <span class="text-sm text-gray-600">Remember me</span>
                </label>

                <div class="flex items-center justify-between pt-2 border-t border-gray-100">
                    @if (Route::has('password.request'))
                        <a href="{{ route('password.request') }}" class="text-xs text-gray-500 hover:text-indigo-600 transition">
                            Forgot your password?
                        </a>
                    @else
                        <span></span>
                    @endif

                    <button type="submit"
                        class="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm">
                        Log in
                    </button>
                </div>
            </form>
        </div>

        <p class="text-center text-xs text-gray-400 mt-6">{{ $siteName }} &copy; {{ date('Y') }}</p>
    </div>

    {{-- Loads Alpine (bundled with Livewire) for the password show/hide toggle --}}
    @livewireScripts
</body>

</html>
