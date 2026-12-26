<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title . ' — ' : '' }}{{ \App\Models\Setting::get('site_name', config('app.name'), 'general') }}</title>
    <x-site-favicon />
    @vite(['resources/sass/admin.scss', 'resources/css/admin.css', 'resources/js/admin.js'])
    @livewireStyles
    @stack('styles')
</head>

<body x-data class="antialiased flex min-h-dvh bg-gray-100"
    :class="$store.sidebar.navOpen && $store.sidebar.mobile ? 'overflow-hidden' : ''">

    {{-- Shared logout form, referenced by sidebar and topbar quick-profile menus --}}
    <form method="POST" action="{{ route('logout') }}" x-ref="logoutForm" class="hidden">
        @csrf
    </form>

    {{-- Sidebar --}}
    @include('layouts.admin.partials.sidebar')

    {{-- Mobile sidebar backdrop --}}
    <div x-cloak x-show="$store.sidebar.navOpen" x-transition.opacity
        @click="$store.sidebar.navOpen = false"
        class="sm:hidden fixed inset-0 z-20 bg-gray-900/50"></div>

    {{-- Page Content --}}


    <div class="min-h-dvh flex-1 w-full min-w-0 p-3 sm:p-4 lg:p-6 bg-gray-100" comment="Page Content">

        @if (app()->isDownForMaintenance())
            <div class="-mx-3 sm:-mx-4 lg:-mx-6 -mt-3 sm:-mt-4 lg:-mt-6 mb-3 sm:mb-4 lg:mb-6 bg-red-600 text-white text-sm font-medium text-center py-2 px-4">
                Maintenance Mode is ON — the public site is inaccessible to visitors.
                @can('site_settings.manage') <a href="{{ route('admin.site-settings') }}" class="underline hover:no-underline ml-1">Turn it off</a> @endcan
            </div>
        @endif

        @include('layouts.admin.partials.topbar')

        {{ $slot }}
    </div>


    <script>
        document.addEventListener('livewire:init', () => {
            Livewire.on('toast', (data) => {
                Toast.fire({ icon: data[0].type, title: data[0].message });
            });
        });
    </script>

    {{-- Toast flashed before a redirect: session()->flash('toast', ['type' => 'success', 'message' => '…']) --}}
    @if (is_array(session('toast')))
        <script>
            window.addEventListener('load', () => {
                const t = @js(session('toast'));
                if (window.Toast) Toast.fire({ icon: t.type ?? 'success', title: t.message ?? '' });
            });
        </script>
    @endif

    <script>
        document.addEventListener('alpine:init', () => {
            // Stores variable globally
            // Below Tailwind's `sm` breakpoint the sidebar is an off-canvas drawer that is always
            // full width, regardless of the desktop collapse preference stored in `full`.
            const mobileQuery = window.matchMedia('(max-width: 639.98px)');
            let savedFull = false;
            try { savedFull = localStorage.getItem('sidebar_full') === 'true'; } catch (e) {}

            Alpine.store('sidebar', {
                full: savedFull,
                active: 'dashboard',
                navOpen: false,
                mobile: mobileQuery.matches,
                // Labels, headings and inline submenus are shown when this is true.
                get expanded() {
                    return this.full || this.mobile;
                },
                init() {
                    mobileQuery.addEventListener('change', (e) => {
                        this.mobile = e.matches;
                        if (!e.matches) this.navOpen = false;
                    });
                },
            });
            Alpine.store('pageName', {
                slug: '',
                name: '',

            });
            // Creating component Dropdown
            Alpine.data('dropdown', () => ({
                open: false,
                box: null,
                init() {
                    this.box = this.$el;   // $root inside toggle() is the icon's own component
                    // Close children when sidebar collapses
                    this.$watch('$store.sidebar.expanded', val => {
                        if (!val) this.open = false;
                    });
                },
                toggle(tab) {
                    this.open = !this.open;
                    Alpine.store('sidebar').active = tab;
                    if (this.open && !Alpine.store('sidebar').expanded) this.$nextTick(() => this.place());
                },
                // Collapsed rail: the submenu opens beside its icon and stays on the screen.
                place() {
                    const panel = this.box.querySelector('[x-show="open"]');
                    const box = this.box.getBoundingClientRect();
                    panel.style.left = (box.right + 12) + 'px';
                    panel.style.top = Math.max(8, Math.min(box.top, window.innerHeight - panel.offsetHeight - 8)) + 'px';
                },
                activeClass: 'bg-gray-800 text-gray-200',
                expandedClass: 'border-l border-gray-400 ml-4 pl-4',
                shrinkedClass: 'sm:fixed sm:shadow-md sm:z-50 sm:bg-gray-900 sm:rounded-md sm:p-4 border-l sm:border-none border-gray-400 ml-4 pl-4 sm:ml-0 w-44 sm:max-h-[95vh] sm:overflow-y-auto'
            }));
            // Creating component Sub Dropdown
            Alpine.data('sub_dropdown', () => ({
                sub_open: false,
                sub_toggle() {
                    this.sub_open = !this.sub_open;
                },
                sub_expandedClass: 'border-l border-gray-400 ml-4 pl-4',
                sub_shrinkedClass: 'sm:absolute top-0 left-28 sm:shadow-md sm:z-10 sm:bg-gray-900 sm:rounded-md sm:p-4 border-l sm:border-none border-gray-400 ml-4 pl-4 sm:ml-0 w-28'
            }));
            // Creating tooltip
            Alpine.data('tooltip', () => ({
                show: false,
                init() {
                    // Collapsed rail: the name shows beside the icon.
                    this.$el.addEventListener('mouseenter', () => {
                        const name = this.$el.querySelector('h1');
                        const box = this.$el.getBoundingClientRect();
                        if (name) Object.assign(name.style, { left: (box.right + 8) + 'px', top: (box.top + 5) + 'px' });
                    });
                },
                visibleClass: 'block sm:fixed sm:z-50 sm:pointer-events-none sm:whitespace-nowrap sm:text-gray-200 sm:border border-gray-800 sm:text-sm sm:bg-gray-900 sm:px-2 sm:py-1 sm:rounded-md'
            }))

        })
    </script>
    @livewire('admin.file.media-picker')
    @can('transaction.manage')
        @livewire('admin.transactions.ask-staff')
    @endcan
    @livewireScripts
    <x-device-fingerprint-script />

    @php
        $vapidPublicKey = \App\Models\PushGatewayConfig::forDriver('web_push')->credentials['vapid_public_key'] ?? null;
    @endphp
    @if ($vapidPublicKey)
        <script>
            (function () {
                if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
                    return;
                }

                function urlBase64ToUint8Array(base64String) {
                    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
                    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
                    const rawData = window.atob(base64);
                    return Uint8Array.from([...rawData].map((char) => char.charCodeAt(0)));
                }

                navigator.serviceWorker.register('/service-worker.js').then(function (registration) {
                    return registration.pushManager.getSubscription().then(function (existing) {
                        if (existing) {
                            return existing;
                        }

                        return Notification.requestPermission().then(function (permission) {
                            if (permission !== 'granted') {
                                return null;
                            }

                            return registration.pushManager.subscribe({
                                userVisibleOnly: true,
                                applicationServerKey: urlBase64ToUint8Array(@json($vapidPublicKey)),
                            });
                        });
                    });
                }).then(function (subscription) {
                    if (!subscription) {
                        return;
                    }

                    fetch(@json(route('admin.push.subscribe')), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                        },
                        body: JSON.stringify(subscription),
                    });
                }).catch(function () {
                    // Best-effort — push is a progressive enhancement, never block the page on failure.
                });
            })();
        </script>
    @endif

    @stack('scripts')
</body>

</html>
