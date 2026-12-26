    {{-- Full-height column: header and footer keep their size, the menu takes whatever is left and
         scrolls inside it, so the sidebar never overflows the viewport on any screen height.
         h-dvh tracks the visible viewport on mobile browsers (address bar shown/hidden). --}}
    <aside class="h-dvh shrink-0 z-30 bg-gray-900 transition-all duration-300 fixed sm:sticky top-0 flex flex-col"
        @keydown.escape.window="$store.sidebar.navOpen = false"
        x-bind:class="{
            'w-64': $store.sidebar.full,
            'w-64 sm:w-20': !$store.sidebar.full,
            'top-0 left-0': $store.sidebar.navOpen,
            'top-0 -left-64 sm:left-0': !$store.sidebar.navOpen
        }">

        @php
            $siteName      = \App\Models\Setting::get('site_name', config('app.name'), 'general');
            // Dark sidebar: the white logo as it is; a coloured one gets a white plate so it can be read.
            $logoWhiteUrl  = site_logo('site_logo_white');
            $logoUrl       = site_logo('site_logo', 'site_logo_black');
            $logoSymbolUrl = site_logo('site_logo_symbol', 'site_logo');
            $initial       = strtoupper(mb_substr($siteName, 0, 1));
        @endphp

        <div class="relative flex items-center border-b border-white/5 h-20 shrink-0">

            <div x-show="$store.sidebar.expanded" x-cloak
                 x-transition:enter="transition-opacity ease-out duration-150"
                 x-transition:enter-start="opacity-0"
                 x-transition:enter-end="opacity-100"
                 class="flex items-center gap-3 px-4 w-full overflow-hidden">
                @if($logoWhiteUrl)
                    <img src="{{ $logoWhiteUrl }}" alt="{{ $siteName }}"
                         class="h-14 w-full object-contain object-left">
                @elseif($logoUrl)
                    {{-- Only the normal logo: logo + site name --}}
                    <img src="{{ $logoUrl }}" alt="{{ $siteName }}"
                         class="h-11 w-auto max-w-[6rem] shrink-0 rounded-lg bg-white p-1 object-contain">
                    <span class="min-w-0 pr-8 sm:pr-0 text-white font-bold text-base tracking-tight truncate leading-tight">{{ $siteName }}</span>
                @else
                    <div class="w-10 h-10 rounded-xl bg-indigo-600 flex items-center justify-center shrink-0 shadow-sm">
                        <span class="text-white font-black text-base leading-none select-none">{{ $initial }}</span>
                    </div>
                    <span class="text-white font-bold text-base tracking-tight truncate leading-none">{{ $siteName }}</span>
                @endif
            </div>

            <div x-show="!$store.sidebar.expanded" x-cloak
                 class="flex items-center justify-center w-full">
                @if($logoSymbolUrl)
                    <img src="{{ $logoSymbolUrl }}" alt="{{ $siteName }}"
                         class="w-10 h-10 rounded-lg bg-white p-1 object-contain">
                @else
                    <div class="w-10 h-10 rounded-xl bg-indigo-600 flex items-center justify-center shadow-sm">
                        <span class="text-white font-black text-base leading-none select-none">{{ $initial }}</span>
                    </div>
                @endif
            </div>

            <button @click="$store.sidebar.full = !$store.sidebar.full; localStorage.setItem('sidebar_full', $store.sidebar.full)"
                class="hidden sm:flex items-center justify-center absolute -right-3 top-1/2 -translate-y-1/2 w-6 h-6 bg-gray-900 border border-gray-700 rounded-full shadow-md focus:outline-none cursor-pointer hover:bg-gray-800 transition">
                <svg class="h-3 w-3 text-gray-400 transition-transform duration-300"
                     :class="$store.sidebar.full ? '' : 'rotate-180'"
                     viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd"
                        d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z"
                        clip-rule="evenodd"/>
                </svg>
            </button>

            {{-- Mobile close button --}}
            <button @click="$store.sidebar.navOpen = false"
                class="sm:hidden absolute right-3 top-1/2 -translate-y-1/2 w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:text-white hover:bg-white/10 transition focus:outline-none">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <div class="flex-1 min-h-0 px-4">
            {{-- Always scrolls, so a short screen never pushes the icons over the footer. The collapsed
                 rail's name tips and flyout submenus are position: fixed (placed by the tooltip /
                 dropdown components in admin.blade.php), so scrolling doesn't clip them. --}}
            <div class="h-full pb-4 overflow-y-auto overflow-x-hidden scrollbar-thin scrollbar-thumb-gray-700 scrollbar-track-transparent"
                :style="$store.sidebar.expanded ? '' : 'margin-right: -1rem; padding-right: 5px; scrollbar-gutter: stable; scrollbar-width: thin; scrollbar-color: #4b5563 transparent'">

                <div class="mt-4 mb-1">
                    <h2 class="text-gray-500 text-md font-semibold" :class="{ 'hidden': !$store.sidebar.expanded }"
                        x-transition>General</h2>
                </div>

                <a href="{{ route('admin.dashboard') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.dashboard' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Dashboard</h1>
                </a>

                @can('transaction.view')

                @php
                    $txNew = \App\Models\Transaction::inShop()->where('status', 'requested')->count();
                    $txUnsettled = \App\Models\Transaction::inShop()->where('status', 'unsettled')->count();
                @endphp
                <a href="{{ route('admin.transactions.pos') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.transactions.pos' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="h-6 w-6">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 15.75V18m-7.5-6.75h.008v.008H8.25v-.008Zm0 2.25h.008v.008H8.25V13.5Zm0 2.25h.008v.008H8.25v-.008Zm0 2.25h.008v.008H8.25V18Zm2.498-6.75h.007v.008h-.007v-.008Zm0 2.25h.007v.008h-.007V13.5Zm0 2.25h.007v.008h-.007v-.008Zm0 2.25h.007v.008h-.007V18Zm2.504-6.75h.008v.008h-.008v-.008Zm0 2.25h.008v.008h-.008V13.5Zm0 2.25h.008v.008h-.008v-.008Zm0 2.25h.008v.008h-.008V18Zm2.498-6.75h.008v.008h-.008v-.008Zm0 2.25h.008v.008h-.008V13.5ZM8.25 6h7.5v2.25h-7.5V6ZM12 2.25c-1.892 0-3.758.11-5.593.322C5.307 2.7 4.5 3.65 4.5 4.757V19.5a2.25 2.25 0 0 0 2.25 2.25h10.5a2.25 2.25 0 0 0 2.25-2.25V4.757c0-1.108-.806-2.057-1.907-2.185A48.507 48.507 0 0 0 12 2.25Z" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        POS</h1>
                    @if ($txNew + $txUnsettled)
                        <span x-cloak :class="$store.sidebar.expanded ? '' : 'sm:hidden'" class="ml-auto px-1.5 rounded-full text-xs bg-emerald-500 text-white">{{ $txNew + $txUnsettled }}</span>
                    @endif
                </a>

                <a href="{{ route('admin.transactions.history') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.transactions.history' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="h-6 w-6">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21 3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Transactions</h1>
                </a>

                @endcan
                @can('agent.view')
                @php $unreadSms = \App\Models\PhoneSms::whereNull('read_at')->count(); @endphp
                <a href="{{ route('admin.agents.sms-inbox') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.agents.sms-inbox' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="h-6 w-6">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0v.243a2.25 2.25 0 0 1-1.07 1.916l-7.5 4.615a2.25 2.25 0 0 1-2.36 0L3.32 8.91a2.25 2.25 0 0 1-1.07-1.916V6.75" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        SMS Inbox</h1>
                    @if ($unreadSms)
                        <span x-cloak :class="$store.sidebar.expanded ? '' : 'sm:hidden'" class="ml-auto px-1.5 rounded-full text-xs bg-indigo-500 text-white">{{ $unreadSms }}</span>
                    @endif
                </a>
                @endcan
                @can('transaction.view')
                <a href="{{ route('admin.customers.index') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ str_starts_with((string) Route::currentRouteName(), 'admin.customers.') ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="h-6 w-6">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Customers</h1>
                    @php $newFaces = \App\Models\CustomerFace::where('status', 'pending')->count(); @endphp
                    @if ($newFaces) <span class="ml-auto px-1.5 rounded-full text-xs bg-amber-500 text-white" title="New faces to link">{{ $newFaces }}</span> @endif
                </a>
                @endcan
                @can('cash.view')
                <a href="{{ route('admin.cash.index') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.cash.index' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="h-6 w-6">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Cash drawer</h1>
                </a>
                @endcan
                @canany(['shop.manage', 'shop.all'])
                <a href="{{ route('admin.shops.index') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.shops.index' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="h-6 w-6">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 21v-7.5a.75.75 0 0 1 .75-.75h3a.75.75 0 0 1 .75.75V21m-4.5 0H2.36m11.14 0H18m0 0h3.64m-1.39 0V9.349M3.75 21V9.349m0 0a3.001 3.001 0 0 0 3.75-.615A2.993 2.993 0 0 0 9.75 9.75c.896 0 1.7-.393 2.25-1.016a2.993 2.993 0 0 0 2.25 1.016c.896 0 1.7-.393 2.25-1.015a3.001 3.001 0 0 0 3.75.614m-16.5 0a3.004 3.004 0 0 1-.621-4.72l1.189-1.19A1.5 1.5 0 0 1 5.378 3h13.243a1.5 1.5 0 0 1 1.06.44l1.19 1.189a3 3 0 0 1-.621 4.72M6.75 18h3.75a.75.75 0 0 0 .75-.75V13.5a.75.75 0 0 0-.75-.75H6.75a.75.75 0 0 0-.75.75v3.75c0 .414.336.75.75.75Z" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Shops</h1>
                </a>
                @endcanany

                @can('upload.manage')
                <a href="{{ route('admin.uploads') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.uploads' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2"
                        stroke="currentColor" class="h-6 w-6">
                        <path stroke-linecap="round" stroke-linejoin="round"
                            d="M12 16.5V9.75m0 0 3 3m-3-3-3 3M6.75 19.5a4.5 4.5 0 0 1-1.41-8.775 5.25 5.25 0 0 1 10.233-2.33 3 3 0 0 1 3.758 3.848A3.752 3.752 0 0 1 18 19.5H6.75Z" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Uploads</h1>
                </a>
                @endcan

                {{-- Profiles: master profiles + login accounts (Users) --}}
                @canany(['profile.view', 'user.view', 'profile_type.view'])
                @php
                    $profilesActive = str_starts_with((string) Route::currentRouteName(), 'admin.profiles.')
                        || Route::currentRouteName() === 'admin.users';
                    $currentProfileType = request()->query('type');
                    $sidebarProfileTypes = \App\Models\ProfileType::active()->ordered()->get(['id', 'name', 'plural_name', 'slug']);
                @endphp
                <div x-data="dropdown" x-init="open = {{ $profilesActive ? 'true' : 'false' }} && $store.sidebar.expanded" class="relative">
                    <div @click="toggle('profiles')" x-data="tooltip" @mouseover="show = true"
                        @mouseleave="show = false"
                        class="flex justify-between text-gray-400 hover:text-gray-200 hover:bg-gray-800 items-center space-x-2 rounded-md p-2 cursor-pointer
                        {{ $profilesActive ? 'text-gray-200 bg-gray-800' : '' }}"
                        :class="{
                            'justify-start': $store.sidebar.expanded,
                            'sm:justify-center': !$store.sidebar.expanded
                        }">
                        <div class="relative flex items-center gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 9h3.75M15 12h3.75M15 15h3.75M4.5 19.5h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Zm6-10.125a1.875 1.875 0 1 1-3.75 0 1.875 1.875 0 0 1 3.75 0Zm1.294 6.336a6.721 6.721 0 0 1-3.17.789 6.721 6.721 0 0 1-3.168-.789 3.376 3.376 0 0 1 6.338 0Z" />
                            </svg>
                            <h1 x-cloak :class="!$store.sidebar.expanded ? (show ? visibleClass : 'sm:hidden') : ''">
                                Profiles
                            </h1>
                        </div>
                        <svg x-cloak :class="$store.sidebar.expanded ? '' : 'sm:hidden'" xmlns="http://www.w3.org/2000/svg"
                            class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd"
                                d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div x-cloak x-show="open" @click.outside="open=false"
                        :class="$store.sidebar.expanded ? expandedClass : shrinkedClass" class="text-gray-400 space-y-3">
                        @can('profile.view')
                            <a href="{{ route('admin.profiles.index') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.profiles.index' && ! $currentProfileType ? 'text-gray-200' : '' }}">
                                All Profiles
                            </a>
                            @foreach($sidebarProfileTypes as $sidebarType)
                                <a href="{{ route('admin.profiles.index', ['type' => $sidebarType->slug]) }}"
                                    class="block hover:text-gray-200 cursor-pointer {{ $profilesActive && $currentProfileType === $sidebarType->slug ? 'text-gray-200' : '' }}">
                                    {{ $sidebarType->pluralLabel() }}
                                </a>
                            @endforeach
                        @endcan
                        @can('user.view')
                        <a href="{{ route('admin.users') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.users' ? 'text-gray-200' : '' }}">
                            Users
                        </a>
                        @endcan
                        @can('profile_type.view')
                            <a href="{{ route('admin.profiles.types') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.profiles.types' ? 'text-gray-200' : '' }}">
                                Profile Types
                            </a>
                        @endcan
                    </div>
                </div>
                @endcanany

                @canany(array_merge(['role.view', 'panel.view', 'device.view', 'device_block.view', 'device_access.view', 'agent.view', 'service.view', 'shop.manage', 'shop.all', 'cash.view', 'request_monitor.view', 'activity_log.view'], ['site_settings.manage', 'developer_tools.view', 'system_health.view', 'license_configuration.view', 'media_settings.view', 'queue_setup.view', 'sms_configuration.view', 'email_configuration.view', 'notification_configuration.view']))
                <div class="mt-4 mb-1">
                    <h2 class="text-gray-500 text-md font-semibold" :class="{ 'hidden': !$store.sidebar.expanded }"
                        x-transition>Settings</h2>
                </div>
                @endcanany

                @canany(['role.view', 'panel.view'])
                @php
                    $permissionsActive = in_array(Route::currentRouteName(), [
                        'admin.roles.list', 'admin.roles.create', 'admin.roles.edit', 'admin.permissions.panels'
                    ]);
                @endphp
                <div x-data="dropdown" x-init="open = {{ $permissionsActive ? 'true' : 'false' }} && $store.sidebar.expanded" class="relative">
                    <div @click="toggle('permissions')" x-data="tooltip" @mouseover="show = true"
                        @mouseleave="show = false"
                        class="flex justify-between text-gray-400 hover:text-gray-200 hover:bg-gray-800 items-center space-x-2 rounded-md p-2 cursor-pointer
                        {{ $permissionsActive ? 'text-gray-200 bg-gray-800' : '' }}"
                        :class="{
                            'justify-start': $store.sidebar.expanded,
                            'sm:justify-center': !$store.sidebar.expanded
                        }">
                        <div class="relative flex items-center gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
                            </svg>
                            <h1 x-cloak :class="!$store.sidebar.expanded ? (show ? visibleClass : 'sm:hidden') : ''">
                                Permissions
                            </h1>
                        </div>
                        <svg x-cloak :class="$store.sidebar.expanded ? '' : 'sm:hidden'" xmlns="http://www.w3.org/2000/svg"
                            class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd"
                                d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div x-cloak x-show="open" @click.outside="open=false"
                        :class="$store.sidebar.expanded ? expandedClass : shrinkedClass" class="text-gray-400 space-y-3">
                        @can('role.view')
                        <a href="{{ route('admin.roles.list') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ in_array(Route::currentRouteName(), ['admin.roles.list', 'admin.roles.create', 'admin.roles.edit']) ? 'text-gray-200' : '' }}">
                            Roles
                        </a>
                        @endcan
                        @can('panel.view')
                        <a href="{{ route('admin.permissions.panels') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.permissions.panels' ? 'text-gray-200' : '' }}">
                            Panels
                        </a>
                        @endcan
                    </div>
                </div>
                @endcanany

                @canany(['device.view', 'device_block.view', 'device_access.view'])
                @php $devicesActive = str_starts_with((string) Route::currentRouteName(), 'admin.devices.'); @endphp
                <div x-data="dropdown" x-init="open = {{ $devicesActive ? 'true' : 'false' }} && $store.sidebar.expanded" class="relative">
                    <div @click="toggle('devices')" x-data="tooltip" @mouseover="show = true" @mouseleave="show = false"
                        class="flex justify-between text-gray-400 hover:text-gray-200 hover:bg-gray-800 items-center space-x-2 rounded-md p-2 cursor-pointer
                        {{ $devicesActive ? 'text-gray-200 bg-gray-800' : '' }}"
                        :class="{ 'justify-start': $store.sidebar.expanded, 'sm:justify-center': !$store.sidebar.expanded }">
                        <div class="relative flex items-center gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 1.5H8.25A2.25 2.25 0 0 0 6 3.75v16.5a2.25 2.25 0 0 0 2.25 2.25h7.5A2.25 2.25 0 0 0 18 20.25V3.75a2.25 2.25 0 0 0-2.25-2.25H13.5m-3 0V3h3V1.5m-3 0h3m-3 18.75h3" />
                            </svg>
                            <h1 x-cloak :class="!$store.sidebar.expanded ? (show ? visibleClass : 'sm:hidden') : ''">Devices</h1>
                        </div>
                        <svg x-cloak :class="$store.sidebar.expanded ? '' : 'sm:hidden'" xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div x-cloak x-show="open" @click.outside="open=false"
                        :class="$store.sidebar.expanded ? expandedClass : shrinkedClass" class="text-gray-400 space-y-3">
                        @can('device.view')
                            <a href="{{ route('admin.devices.index') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ in_array(Route::currentRouteName(), ['admin.devices.index', 'admin.devices.show']) ? 'text-gray-200' : '' }}">All Devices</a>
                            <a href="{{ route('admin.devices.active') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.devices.active' ? 'text-gray-200' : '' }}">Active Now</a>
                            <a href="{{ route('admin.devices.sessions') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.devices.sessions' ? 'text-gray-200' : '' }}">Signed-in Sessions</a>
                        @endcan
                        @can('device_block.view')
                            <a href="{{ route('admin.devices.blocks') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.devices.blocks' ? 'text-gray-200' : '' }}">Blocks</a>
                        @endcan
                        @can('device_access.view')
                            <a href="{{ route('admin.devices.access') }}"
                                class="flex items-center justify-between gap-2 hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.devices.access' ? 'text-gray-200' : '' }}">
                                Access Requests
                                @php $pendingAccess = \App\Models\DeviceApproval::where('status', 'pending')->count(); @endphp
                                @if ($pendingAccess)
                                    <span class="px-1.5 rounded-full text-xs bg-amber-500 text-white">{{ $pendingAccess }}</span>
                                @endif
                            </a>
                        @endcan
                    </div>
                </div>
                @endcanany

                @if (auth()->user()->canAny(['agent.view', 'service.view', 'shop.manage', 'shop.all']) || (auth()->user()->can('cash.view') && ! \App\Services\Shops\Shops::hides('profit')))
                @php
                    $agentsActive = in_array(Route::currentRouteName(), ['admin.agents.index', 'admin.agents.show', 'admin.agents.sims'], true) || in_array(Route::currentRouteName(), ['admin.services.index', 'admin.services.display', 'admin.wallets.index', 'admin.wallets.library', 'admin.shops.commission'], true);
                    $pendingAgents = auth()->user()->can('agent.view') ? \App\Models\AgentDevice::where('status', 'pending')->count() : 0;
                @endphp
                <div x-data="dropdown" x-init="open = {{ $agentsActive ? 'true' : 'false' }} && $store.sidebar.expanded" class="relative">
                    <div @click="toggle('agents')" x-data="tooltip" @mouseover="show = true" @mouseleave="show = false"
                        class="flex justify-between text-gray-400 hover:text-gray-200 hover:bg-gray-800 items-center space-x-2 rounded-md p-2 cursor-pointer
                        {{ $agentsActive ? 'text-gray-200 bg-gray-800' : '' }}"
                        :class="{ 'justify-start': $store.sidebar.expanded, 'sm:justify-center': !$store.sidebar.expanded }">
                        <div class="relative flex items-center gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8.288 15.038a5.25 5.25 0 0 1 7.424 0M5.106 11.856c3.807-3.808 9.98-3.808 13.788 0M1.924 8.674c5.565-5.565 14.587-5.565 20.152 0M12.53 18.22l-.53.53-.53-.53a.75.75 0 0 1 1.06 0Z" />
                            </svg>
                            <h1 x-cloak :class="!$store.sidebar.expanded ? (show ? visibleClass : 'sm:hidden') : ''">Services</h1>
                            @if ($pendingAgents)
                                <span class="absolute -top-1 -left-1 w-2 h-2 rounded-full bg-amber-500"></span>
                            @endif
                        </div>
                        <svg x-cloak :class="$store.sidebar.expanded ? '' : 'sm:hidden'" xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div x-cloak x-show="open" @click.outside="open=false"
                        :class="$store.sidebar.expanded ? expandedClass : shrinkedClass" class="text-gray-400 space-y-3">
                        @can('agent.view')
                            <a href="{{ route('admin.agents.index') }}"
                                class="flex items-center justify-between gap-2 hover:text-gray-200 cursor-pointer {{ in_array(Route::currentRouteName(), ['admin.agents.index', 'admin.agents.show'], true) ? 'text-gray-200' : '' }}">
                                All Phones
                                @if ($pendingAgents)
                                    <span class="px-1.5 rounded-full text-xs bg-amber-500 text-white">{{ $pendingAgents }}</span>
                                @endif
                            </a>
                            <a href="{{ route('admin.agents.sims') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.agents.sims' ? 'text-gray-200' : '' }}">All SIMs</a>
                        @endcan
                        @can('service.view')
                            <a href="{{ route('admin.services.index') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.services.index' ? 'text-gray-200' : '' }}">Services</a>
                            <a href="{{ route('admin.services.display') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.services.display' ? 'text-gray-200' : '' }}">Display</a>
                            <a href="{{ route('admin.wallets.index') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.wallets.index' ? 'text-gray-200' : '' }}">Wallets</a>
                            <a href="{{ route('admin.wallets.library') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.wallets.library' ? 'text-gray-200' : '' }}">Library</a>
                        @endcan
                        @if (auth()->user()->canAny(['shop.manage', 'shop.all']) || (auth()->user()->can('cash.view') && ! \App\Services\Shops\Shops::hides('profit')))
                            <a href="{{ route('admin.shops.commission') }}"
                                class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.shops.commission' ? 'text-gray-200' : '' }}">Commission</a>
                        @endif
                    </div>
                </div>
                @endif

                @can('request_monitor.view')
                <a href="{{ route('admin.request-monitor') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.request-monitor' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3v11.25A2.25 2.25 0 0 0 6 16.5h2.25M3.75 3h-1.5m1.5 0h16.5m0 0h1.5m-1.5 0v11.25A2.25 2.25 0 0 1 18 16.5h-2.25m-7.5 0h7.5m-7.5 0-1 3m8.5-3 1 3m0 0 .5 1.5m-.5-1.5h-9.5m0 0-.5 1.5m.75-9 3-3 2.148 2.148A12.061 12.061 0 0 1 16.5 7.605" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Request Monitor</h1>
                </a>
                @endcan

                @can('activity_log.view')
                <a href="{{ route('admin.activity-log') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.activity-log' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Activity Log</h1>
                </a>
                @endcan

                @can('site_settings.manage')
                <a href="{{ route('admin.site-settings') }}" x-data="tooltip" x-on:mouseover="show = true"
                    x-on:mouseleave="show = false"
                    class="relative flex items-center hover:text-gray-200 hover:bg-gray-800 space-x-2 rounded-md p-2 cursor-pointer justify-start text-gray-400
                    {{ Route::currentRouteName() == 'admin.site-settings' ? 'text-gray-200 bg-gray-800' : '' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.325.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 0 1 1.37.49l1.296 2.247a1.125 1.125 0 0 1-.26 1.431l-1.003.827c-.293.241-.438.613-.43.992a7.723 7.723 0 0 1 0 .255c-.008.378.137.75.43.991l1.004.827c.424.35.534.955.26 1.43l-1.298 2.247a1.125 1.125 0 0 1-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.47 6.47 0 0 1-.22.128c-.331.183-.581.495-.644.869l-.213 1.281c-.09.543-.56.94-1.11.94h-2.594c-.55 0-1.019-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 0 1-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 0 1-1.369-.49l-1.297-2.247a1.125 1.125 0 0 1 .26-1.431l1.004-.827c.292-.24.437-.613.43-.991a6.932 6.932 0 0 1 0-.255c.007-.38-.138-.751-.43-.992l-1.004-.827a1.125 1.125 0 0 1-.26-1.43l1.297-2.247a1.125 1.125 0 0 1 1.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.086.22-.128.332-.183.582-.495.644-.869l.214-1.28Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                    </svg>
                    <h1 x-cloak x-bind:class="!$store.sidebar.expanded && show ? visibleClass : '' || !$store.sidebar.expanded ? 'sm:hidden' : ''">
                        Site Settings</h1>
                </a>
                @endcan

                @canany(['site_settings.manage', 'developer_tools.view', 'system_health.view', 'license_configuration.view', 'media_settings.view', 'queue_setup.view', 'sms_configuration.view', 'email_configuration.view', 'notification_configuration.view'])
                @php
                    $languagesActive = in_array(Route::currentRouteName(), [
                        'admin.settings.languages', 'admin.settings.languages.create', 'admin.settings.languages.edit'
                    ]);
                    $advanceActive = $languagesActive || in_array(Route::currentRouteName(), [
                        'admin.settings.advance.developer-tools', 'admin.settings.advance.system-health', 'admin.settings.advance.license-configuration',
                        'admin.settings.advance.media', 'admin.settings.advance.queue-setup'
                    ]) || str_starts_with(Route::currentRouteName(), 'admin.settings.advance.sms-configuration.')
                        || str_starts_with(Route::currentRouteName(), 'admin.settings.advance.email-configuration.')
                        || str_starts_with(Route::currentRouteName(), 'admin.settings.advance.notification-configuration.');
                @endphp
                <div x-data="dropdown" x-init="open = {{ $advanceActive ? 'true' : 'false' }} && $store.sidebar.expanded" class="relative">
                    <div @click="toggle('advance')" x-data="tooltip" @mouseover="show = true"
                        @mouseleave="show = false"
                        class="flex justify-between text-gray-400 hover:text-gray-200 hover:bg-gray-800 items-center space-x-2 rounded-md p-2 cursor-pointer
                        {{ $advanceActive ? 'text-gray-200 bg-gray-800' : '' }}"
                        :class="{
                            'justify-start': $store.sidebar.expanded,
                            'sm:justify-center': !$store.sidebar.expanded
                        }">
                        <div class="relative flex items-center gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M14.25 9.75 16.5 12l-2.25 2.25m-4.5 0L7.5 12l2.25-2.25M6 20.25h12A2.25 2.25 0 0 0 20.25 18V6A2.25 2.25 0 0 0 18 3.75H6A2.25 2.25 0 0 0 3.75 6v12A2.25 2.25 0 0 0 6 20.25Z" />
                            </svg>
                            <h1 x-cloak :class="!$store.sidebar.expanded ? (show ? visibleClass : 'sm:hidden') : ''">
                                Advance
                            </h1>
                        </div>
                        <svg x-cloak :class="$store.sidebar.expanded ? '' : 'sm:hidden'" xmlns="http://www.w3.org/2000/svg"
                            class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd"
                                d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div x-cloak x-show="open" @click.outside="open=false"
                        :class="$store.sidebar.expanded ? expandedClass : shrinkedClass" class="text-gray-400 space-y-3">
                        @can('site_settings.manage')
                        <a href="{{ route('admin.settings.languages') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ $languagesActive ? 'text-gray-200' : '' }}">
                            Languages
                        </a>
                        @endcan
                        @can('developer_tools.view')
                        <a href="{{ route('admin.settings.advance.developer-tools') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.settings.advance.developer-tools' ? 'text-gray-200' : '' }}">
                            Developer Tools
                        </a>
                        @endcan
                        @can('system_health.view')
                        <a href="{{ route('admin.settings.advance.system-health') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.settings.advance.system-health' ? 'text-gray-200' : '' }}">
                            System Health
                        </a>
                        @endcan
                        @can('license_configuration.view')
                        <a href="{{ route('admin.settings.advance.license-configuration') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.settings.advance.license-configuration' ? 'text-gray-200' : '' }}">
                            License Configuration
                        </a>
                        @endcan
                        @can('media_settings.view')
                        <a href="{{ route('admin.settings.advance.media') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.settings.advance.media' ? 'text-gray-200' : '' }}">
                            Media
                        </a>
                        @endcan
                        @can('queue_setup.view')
                        <a href="{{ route('admin.settings.advance.queue-setup') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ Route::currentRouteName() === 'admin.settings.advance.queue-setup' ? 'text-gray-200' : '' }}">
                            Queue Setup
                        </a>
                        @endcan
                        @can('sms_configuration.view')
                        <a href="{{ route('admin.settings.advance.sms-configuration.dashboard') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ str_starts_with(Route::currentRouteName(), 'admin.settings.advance.sms-configuration.') ? 'text-gray-200' : '' }}">
                            SMS Configuration
                        </a>
                        @endcan
                        @can('email_configuration.view')
                        <a href="{{ route('admin.settings.advance.email-configuration.providers') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ str_starts_with(Route::currentRouteName(), 'admin.settings.advance.email-configuration.') ? 'text-gray-200' : '' }}">
                            Email Configuration
                        </a>
                        @endcan
                        @can('notification_configuration.view')
                        <a href="{{ route('admin.settings.advance.notification-configuration.dashboard') }}"
                            class="block hover:text-gray-200 cursor-pointer {{ str_starts_with(Route::currentRouteName(), 'admin.settings.advance.notification-configuration.') ? 'text-gray-200' : '' }}">
                            Notification Configuration
                        </a>
                        @endcan
                    </div>
                </div>
                @endcanany

            </div>
        </div>

        <div class="shrink-0">
            <hr class="border-gray-700">

            <div x-data="{ openProfile: false }" class="relative px-2 py-2">
                <div @click="openProfile = !openProfile"
                    class="flex items-center justify-between rounded-md p-2 cursor-pointer text-gray-300 hover:bg-gray-800 hover:text-white transition"
                    :class="{
                        'justify-center': !$store.sidebar.expanded,
                        'justify-between': $store.sidebar.expanded
                    }">
                    <div class="flex items-center gap-3 overflow-hidden">
                        <img src="{{ auth()->user()->avatarUrl() }}" onerror="this.onerror=null;this.src='{{ auth()->user()->initialsAvatarUrl() }}'"
                            alt="Profile"
                            class="w-10 h-10 rounded-full object-cover border border-gray-700 shrink-0">
                        <div x-cloak x-show="$store.sidebar.expanded" x-transition class="min-w-0">
                            <h4 class="text-sm font-semibold text-white truncate">{{ auth()->user()->name }}</h4>
                            <p class="text-xs text-gray-400 truncate">{{ auth()->user()->email }}</p>
                        </div>
                    </div>
                    <svg x-cloak x-show="$store.sidebar.expanded"
                        xmlns="http://www.w3.org/2000/svg"
                        class="w-4 h-4 text-gray-400 transition-transform"
                        :class="{ 'rotate-180': openProfile }"
                        fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                    </svg>
                </div>

                <div x-cloak x-show="openProfile" x-transition
                    @click.outside="openProfile = false"
                    {{-- Expanded / mobile: opens above the profile row. Collapsed desktop rail (w-20) is too
                         narrow for it, so it opens beside the rail instead. --}}
                    :class="$store.sidebar.expanded ? '' : 'sm:left-full sm:right-auto sm:bottom-2 sm:ml-2 sm:w-48'"
                    class="absolute bottom-16 left-2 right-2 bg-gray-800 border border-gray-700 rounded-lg shadow-lg overflow-hidden z-50">
                    <a href="{{ route('admin.profile') }}"
                        class="block px-4 py-3 text-sm text-gray-300 hover:bg-gray-700 hover:text-white">
                        My Profile
                    </a>
                    <a href="{{ route('admin.settings') }}"
                        class="block px-4 py-3 text-sm text-gray-300 hover:bg-gray-700 hover:text-white">
                        Account Settings
                    </a>
                    <button type="button" @click="$refs.logoutForm.submit()"
                        class="w-full text-left px-4 py-3 text-sm text-red-400 hover:bg-gray-700">
                        Logout
                    </button>
                </div>
            </div>

            <div class="px-4 py-3 flex items-center gap-2"
                :class="$store.sidebar.expanded ? 'justify-between' : 'sm:justify-center'">
                <span x-cloak x-show="$store.sidebar.expanded" class="text-xs text-gray-600">
                    {{ config('app.name') }}
                </span>
                <span class="text-xs font-mono text-gray-600">v{{ config('app.version') }}</span>
            </div>
        </div>
    </aside>
