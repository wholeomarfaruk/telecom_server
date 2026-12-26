@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tabs = [
        'new' => ['New', 'bx-bell', 'text-indigo-600'],
        'active' => ['Sending', 'bx-loader-circle', 'text-sky-600'],
        'review' => ['Check', 'bx-error', 'text-orange-600'],
        'cashout' => ['Cash out', 'bx-down-arrow-circle', 'text-emerald-600'],
        'due' => ['Due', 'bx-time-five', 'text-red-500'],
        'done' => ['Today done', 'bx-check-double', 'text-gray-600'],
    ];
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
    $attention = $walletSms->filter(fn ($m) => $m->flag !== null || in_array($m->outcome, \App\Livewire\Admin\Transactions\Pos::SMS_ATTENTION, true))->count();
    $balanceTotal = $balances->sum(fn ($a) => (float) $a->balance);
@endphp
<div x-data="{
        sound: localStorage.getItem('pos-sound') !== 'off',
        toggleSound() { this.sound = ! this.sound; localStorage.setItem('pos-sound', this.sound ? 'on' : 'off'); if (this.sound) this.beep(); },
        beep() {
            if (! this.sound) return;
            try {
                const c = new (window.AudioContext || window.webkitAudioContext)();
                const o = c.createOscillator(), g = c.createGain();
                o.connect(g); g.connect(c.destination); g.gain.value = 0.15; o.frequency.value = 880; o.start();
                setTimeout(() => o.frequency.value = 1320, 160);
                setTimeout(() => { o.stop(); c.close(); }, 380);
            } catch (e) {}
        }
    }"
    x-init="$store.pageName = { name: 'POS', slug: 'pos' }"
    x-on:pos-new-request.window="beep()"
    x-on:keydown.window="
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName) || $event.ctrlKey || $event.metaKey || $event.altKey || $wire.addModal || $wire.editModal || $wire.miModal || $wire.balModal || $wire.actModal || $wire.detailId || $wire.pinModal || $wire.drawer) return;
        if ($event.key === 'n' || $event.key === 'N') { $event.preventDefault(); $wire.openAdd(); }
        if ($event.key === '/') { $event.preventDefault(); $root.querySelector('[data-pos-search]')?.focus(); }
    "
    @unless ($addModal || $actModal || $detailId || $pinModal || $editModal || $miModal || $balModal) wire:poll.3s @endunless>

    {{-- ── Header: today's numbers · phones · tools ── --}}
    <div class="flex flex-wrap items-center gap-2 mb-3">
        <div class="grid grid-cols-2 sm:grid-cols-3 {{ \App\Services\Shops\Shops::hides('profit') ? 'lg:grid-cols-4' : 'lg:grid-cols-5' }} gap-2 flex-1 min-w-[16rem] lg:min-w-[40rem]">
            @foreach ([['Sale today', $stats['sold'], 'text-gray-800', 'bx-up-arrow-alt'], ['Received today', $stats['received'], 'text-emerald-600', 'bx-down-arrow-alt'], ['Unsettled', $stats['unsettled'], 'text-orange-600', 'bx-time'], ['Due', $stats['due'], 'text-red-500', 'bx-error-circle'], ['Profit today', $stats['profit'], 'text-indigo-600', 'bx-gift']] as [$label, $value, $color, $icon])
                @continue($loop->last && \App\Services\Shops\Shops::hides('profit'))
                <div class="bg-white rounded-xl border border-gray-200 px-3 py-2 {{ $loop->last ? 'hidden lg:block' : '' }}"
                    @if ($loop->last) title="{{ 'Service charge ' . $tk($stats['charges']) . ' + commission ' . $tk($stats['commission']) . ' − fees ' . $tk($stats['fees']) }}" @endif>
                    <p class="flex items-center gap-1 text-[11px] text-gray-400 truncate"><i class="bx {{ $icon }}"></i> {{ $label }}</p>
                    <p class="text-base font-semibold leading-tight {{ $color }}">{{ $tk($value) }}</p>
                </div>
            @endforeach
        </div>
        <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
            {{-- The shop's fund: what it can still send --}}
            @if ($fund)
                @php $fundTone = $fund['available'] <= 0 ? 'border-red-300 bg-red-50 text-red-700' : ($fund['available'] < $fund['low'] ? 'border-amber-300 bg-amber-50 text-amber-700' : 'border-gray-200 bg-white text-gray-600'); @endphp
                @php
                    $fundTitle = $fund['shop']->name . ' · ' . ($fund['available'] <= 0 ? 'no fund — nobody can send until fund is added' : 'fund this shop can still send');
                    $fundInner = '<i class="bx bx-coin-stack text-base"></i> Fund <span class="font-semibold">' . e($tk($fund['available'])) . '</span>';
                @endphp
                @can('shop.manage')
                    <a href="{{ route('admin.shops.index') }}" wire:navigate title="{{ $fundTitle }}" class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border text-xs font-medium {{ $fundTone }}">{!! $fundInner !!}</a>
                @else
                    <span title="{{ $fundTitle }}" class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border text-xs font-medium {{ $fundTone }}">{!! $fundInner !!}</span>
                @endcan
            @endif
            {{-- The shop's cash drawer --}}
            @if ($allShops)
                <span class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-amber-200 bg-amber-50 text-xs font-medium text-amber-700" title="Pick a shop at the top to add requests or settle">
                    <i class="bx bx-store text-base"></i> All shops · view only
                </span>
            @elseif ($cashInDrawer !== null)
                <a href="{{ route('admin.cash.index') }}" wire:navigate title="{{ $shop->name }} · cash that should be in the drawer"
                    class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-gray-200 bg-white text-xs font-medium text-gray-600 hover:bg-gray-50">
                    <i class="bx bx-wallet text-base text-gray-400"></i> Drawer <span class="font-semibold text-gray-800">{{ $tk($cashInDrawer) }}</span>
                </a>
            @endif
            {{-- Phones: how many are online / offline (Shops → What they see) --}}
            @if ($phones !== null)
                @php [$on, $off] = $phones->partition(fn ($p) => $p['online']); @endphp
                <a @can('agent.view') href="{{ route('admin.agents.index') }}" wire:navigate @endcan title="{{ $phones->map(fn ($p) => $p['name'] . ' · ' . ($p['online'] ? 'online' : 'offline'))->implode("\n") ?: 'Phones' }}"
                    class="h-10 inline-flex items-center gap-2.5 px-3 rounded-xl border border-gray-200 bg-white text-xs font-medium text-gray-600 whitespace-nowrap hover:bg-gray-50">
                    <i class="bx bx-mobile-alt text-base text-gray-400"></i>
                    @if ($phones->isEmpty())
                        <span class="text-amber-600">No phone</span>
                    @else
                        <span class="inline-flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-emerald-500"></span> {{ $on->count() }} online</span>
                        <span class="inline-flex items-center gap-1 {{ $off->isNotEmpty() ? 'text-red-600' : 'text-gray-400' }}"><span class="w-2 h-2 rounded-full {{ $off->isNotEmpty() ? 'bg-red-500' : 'bg-gray-300' }}"></span> {{ $off->count() }} offline</span>
                    @endif
                </a>
            @endif
            <button type="button" @click="toggleSound()" :title="sound ? 'Sound on' : 'Sound off'"
                class="w-10 h-10 inline-flex items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-500 hover:bg-gray-50">
                <i class="bx text-xl" :class="sound ? 'bx-volume-full' : 'bx-volume-mute'"></i>
            </button>
            <button type="button" wire:click="$set('pinModal', true)" title="{{ $hasPin ? 'Change action PIN' : 'Set action PIN' }}"
                class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border text-sm font-medium {{ $hasPin ? 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50' : 'border-amber-300 bg-amber-50 text-amber-700' }}">
                <i class="bx bx-key"></i> <span class="hidden sm:inline">{{ $hasPin ? 'PIN' : 'Set PIN' }}</span>
            </button>
            @if ($offerTiles)
                <button type="button" @click="$dispatch('open-offers')" title="See the operator's offers for a number"
                    class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-gray-200 bg-white text-sm font-medium text-gray-600 hover:bg-gray-50">
                    <i class="bx bx-purchase-tag"></i> Offers
                </button>
            @endif
            @can('transaction.create')
                <button type="button" wire:click="openAdd" title="Add request (N)"
                    class="h-10 inline-flex items-center gap-1.5 px-4 rounded-xl text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm">
                    <i class="bx bx-plus"></i> Add request
                </button>
            @endcan
        </div>
    </div>

    {{-- Quick view (small screens: the side column is further down) --}}
    <div class="xl:hidden flex gap-2 mb-3 overflow-x-auto pb-1">
        <button type="button" wire:click="openDrawer('cashout')"
            class="shrink-0 h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border text-sm font-medium {{ $counts['cashout'] ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'border-gray-200 bg-white text-gray-600' }}">
            <i class="bx bx-down-arrow-circle text-lg"></i> Cash out
            @if ($counts['cashout']) <span class="px-1.5 rounded-full text-xs bg-emerald-600 text-white">{{ $counts['cashout'] }}</span> @endif
        </button>
        @if (in_array('sms', $drawers, true))
        <button type="button" wire:click="openDrawer('sms')"
            class="shrink-0 h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border text-sm font-medium {{ $attention ? 'border-orange-300 bg-orange-50 text-orange-700' : 'border-gray-200 bg-white text-gray-600' }}">
            <i class="bx bx-message-square-detail text-lg"></i> SMS
            @if ($attention) <span class="px-1.5 rounded-full text-xs bg-orange-500 text-white">{{ $attention }}</span> @endif
        </button>
        @endif
        @if (in_array('balance', $drawers, true))
        <button type="button" wire:click="openDrawer('balance')"
            class="shrink-0 h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-gray-200 bg-white text-sm font-medium text-gray-600">
            <i class="bx bx-wallet text-lg"></i> {{ $tk($balanceTotal) }}
        </button>
        @endif
        @if ($gaps->isNotEmpty())
            <button type="button" wire:click="openDrawer('gaps')"
                class="shrink-0 h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-amber-300 bg-amber-50 text-sm font-medium text-amber-700">
                <i class="bx bx-error text-lg"></i> Gaps <span class="px-1.5 rounded-full text-xs bg-amber-500 text-white">{{ $gaps->count() }}</span>
            </button>
        @endif
    </div>

    @unless ($hasPin)
        <div class="mb-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-700">
            Set your <b>action PIN</b> — it is asked every time you send money, settle a cash out or take a due payment.
        </div>
    @endunless

    {{-- ── Work area: one screen on a laptop (each column scrolls inside) ── --}}
    <div class="grid grid-cols-1 gap-3 xl:grid-cols-[minmax(0,1fr)_23rem] xl:h-[calc(100dvh-12.5rem)] xl:min-h-[30rem]">
    <div class="flex flex-col min-h-0 gap-3">
    <div class="flex-1 min-h-0 flex flex-col bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        {{-- Tabs --}}
        <div class="shrink-0 flex flex-wrap items-center gap-2 px-3 py-2.5 border-b border-gray-100">
            <div class="flex gap-1 overflow-x-auto max-w-full">
                @foreach ($tabs as $key => [$label, $icon, $color])
                    <button type="button" wire:click="$set('tab', '{{ $key }}')"
                        class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg transition {{ $tab === $key ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100' }}">
                        <i class="bx {{ $icon }} {{ $tab === $key ? '' : $color }}"></i> {{ $label }}
                        @if ($counts[$key])
                            <span class="px-1.5 rounded-full text-xs {{ $tab === $key ? 'bg-white/20' : ($key === 'new' ? 'bg-indigo-600 text-white' : ($key === 'review' ? 'bg-orange-500 text-white' : 'bg-gray-100 text-gray-600')) }}">{{ $counts[$key] }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
            <div class="relative ml-auto w-full sm:w-56">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input data-pos-search wire:model.live.debounce.300ms="search" type="text" placeholder="Search…  ( / )"
                    class="w-full h-9 pl-9 pr-3 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
        </div>

        {{-- Rows. By the list's own width (the side column takes some): narrow = the buttons go under the item, @3xl = all on one line --}}
        <div class="@container flex-1 min-h-0 overflow-y-auto divide-y divide-gray-100">
            @forelse ($rows as $tx)
                @php
                    // Whose number is it? "+ Save" when it isn't kept under a customer yet.
                    $digits = \App\Models\CustomerAccount::digits($tx->customer_number);
                    $canSave = strlen($digits) >= 4 && ! $tx->hidesNumber() && auth()->user()->canAny(['transaction.manage', 'profile.edit']);
                    $owner = $canSave && ! $tx->profile ? ($numberOwners[$digits] ?? null) : null;
                    $save = match (true) {
                        ! $canSave || $owner !== null => null,
                        ! $tx->profile => ['openSaveNumber', '+ Save to customer', 'Pick or add the customer and save this number under them'],
                        ! isset($savedNumbers[$tx->profile_id . '|' . $digits]) => ['saveNumberToCustomer', '+ Save to ' . \Illuminate\Support\Str::limit($tx->profile->display_name, 14),
                            "Save this number under {$tx->profile->display_name}: it comes up by itself next time"],
                        default => null,
                    };
                @endphp
                <div wire:key="tx-{{ $tx->id }}" class="px-3 sm:px-4 py-2.5 hover:bg-gray-50/60 {{ $tx->needsCheck() ? 'bg-red-50/60' : '' }}">
                    <div class="flex flex-wrap items-start gap-x-2 @3xl:flex-nowrap @3xl:items-center @3xl:gap-x-3">
                        {{-- What --}}
                        <button type="button" wire:click="openDetail({{ $tx->id }})" class="flex items-start @3xl:items-center gap-2 @3xl:gap-3 min-w-0 flex-1 text-left">
                            @if ($tx->logoUrl())
                                <img src="{{ $tx->logoUrl() }}" alt="" class="w-10 h-10 rounded-lg object-contain bg-white border border-gray-100 shrink-0">
                            @else
                                <span class="w-10 h-10 rounded-lg {{ $tx->direction === '+' ? 'bg-emerald-50 text-emerald-600' : 'bg-indigo-50 text-indigo-600' }} flex items-center justify-center shrink-0">
                                    <i class="bx {{ $tx->direction === '+' ? 'bx-down-arrow-alt' : 'bx-up-arrow-alt' }} text-xl"></i>
                                </span>
                            @endif
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-gray-800 leading-tight line-clamp-2">{{ $tx->title() }}</span>
                                <span class="block @3xl:hidden text-sm font-mono font-semibold text-gray-700">{{ $tx->shownNumber() ?? '—' }}</span>
                                <span class="line-clamp-2 @3xl:line-clamp-1 break-words text-[11px] text-gray-400">
                                    {{ local_time($tx->created_at)?->format('h:i A') }} · {{ $tx->reference }}
                                    @if ($tx->customer_name && ! $tx->hidesNumber()) · {{ $tx->customer_name }} @endif
                                    @if ($tx->face_score !== null) <i class="bx bx-face text-indigo-500" title="Customer known by face on the tablet ({{ number_format((float) $tx->face_score * 100) }}% sure). Check it is them."></i> @endif
                                    @if ($tx->channel === 'customer') · <span class="text-indigo-500">customer</span> @endif
                                    @if ($tx->phone && ! \App\Services\Shops\Shops::hides('sim')) · {{ $tx->simLabel() }} @endif
                                </span>
                            </span>
                        </button>

                        {{-- Number --}}
                        <div class="hidden @3xl:block w-36 shrink-0">
                            <span class="block text-sm font-mono font-semibold text-gray-800 select-all">{{ $tx->shownNumber() ?? '—' }}</span>
                            <span class="block text-[11px] text-gray-400">{{ $tx->direction === '+' ? 'from' : 'to' }}{{ $tx->account_type ? ' · ' . $tx->account_type : '' }}</span>
                            @if ($owner !== null)
                                <span class="block text-[11px] text-gray-400 truncate max-w-full" title="Already saved under this customer">{{ \Illuminate\Support\Str::limit($owner, 14) }}'s number</span>
                            @elseif ($save)
                                <button type="button" wire:click="{{ $save[0] }}({{ $tx->id }})" class="text-[11px] font-medium text-indigo-600 hover:underline truncate max-w-full" title="{{ $save[2] }}">{{ $save[1] }}</button>
                            @endif
                        </div>

                        {{-- Amount + status --}}
                        <div class="max-w-[45%] @3xl:w-28 @3xl:max-w-none shrink-0 text-right">
                            <span class="block text-base font-bold leading-tight {{ $tx->direction === '+' ? 'text-emerald-600' : 'text-gray-900' }}">{{ $tx->direction }}{{ $tk($tx->amount) }}</span>
                            @if ($tx->serviceCharge())
                                <span class="block text-[11px] {{ $tx->serviceCharge() > 0 ? 'text-emerald-600' : 'text-red-500' }}" title="Customer paid {{ $tk($tx->charged) }}">paid {{ $tk($tx->charged) }}</span>
                            @endif
                            <span class="inline-flex flex-wrap justify-end gap-1 mt-0.5">
                                <span class="px-1.5 py-px rounded-full text-[11px] font-medium {{ \App\Models\Transaction::statusColor($tx->status) }}">{{ \App\Models\Transaction::statusLabel($tx->status) }}</span>
                                @if ($tx->payment_status && $tx->payment_status !== 'unpaid')
                                    <span class="px-1.5 py-px rounded-full text-[11px] font-medium {{ \App\Models\Transaction::paymentColor($tx->payment_status) }}">{{ \App\Models\Transaction::paymentLabel($tx->payment_status) }}</span>
                                @endif
                            </span>
                        </div>

                        {{-- Actions --}}
                        <div class="flex w-full flex-wrap items-center gap-x-1.5 *:mt-2 @3xl:w-auto @3xl:shrink-0 @3xl:flex-nowrap @3xl:justify-end @3xl:gap-x-1 @3xl:*:mt-0">
                            @can('transaction.manage')
                                @if ($tx->status === 'requested')
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'send')" class="inline-flex items-center gap-1 px-3 py-1.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"><i class="bx bx-send"></i> Send</button>
                                @endif
                                @if ($tx->status === 'unsettled' && $tx->needsCheck())
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'verify')" class="inline-flex items-center gap-1 px-2.5 py-1.5 text-sm font-medium text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg hover:bg-emerald-100"><i class="bx bx-check-shield"></i> Genuine</button>
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'fake')" class="inline-flex items-center gap-1 px-2.5 py-1.5 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700"><i class="bx bx-block"></i> Fake</button>
                                @elseif ($tx->status === 'unsettled')
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'settle')" class="inline-flex items-center gap-1 px-3 py-1.5 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700"><i class="bx bx-check"></i> Settle</button>
                                @endif
                                @if ($tx->status === 'review')
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'resolve')" class="inline-flex items-center gap-1 px-3 py-1.5 text-sm font-medium text-white bg-orange-500 rounded-lg hover:bg-orange-600"><i class="bx bx-search-alt"></i> Resolve</button>
                                @elseif (in_array($tx->status, ['processing', 'waiting'], true))
                                    {{-- Stuck on the phone (connection lost, USSD hung): staff checks and decides --}}
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'resolve')" title="Check the phone / wallet, then mark successful or failed" class="inline-flex items-center gap-1 px-2.5 py-1.5 text-sm font-medium text-orange-600 bg-orange-50 border border-orange-200 rounded-lg hover:bg-orange-100"><i class="bx bx-search-alt"></i> Resolve</button>
                                @endif
                                @if (in_array($tx->status, ['review', 'failed'], true))
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'retry')" title="Only if you checked the money did NOT go" class="inline-flex items-center gap-1 px-2.5 py-1.5 text-sm font-medium text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg hover:bg-indigo-100"><i class="bx bx-redo"></i> Send again</button>
                                @endif
                                @if ($tx->payment_status === 'due' && $tab === 'due')
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'paid')" class="inline-flex items-center gap-1 px-3 py-1.5 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700"><i class="bx bx-money"></i> Paid</button>
                                @endif
                                @if (\App\Services\Transactions\TransactionService::editable($tx))
                                    <button type="button" wire:click="openEdit({{ $tx->id }})" title="Edit" class="w-9 h-9 @3xl:w-8 @3xl:h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600"><i class="bx bx-edit-alt text-lg"></i></button>
                                @endif
                                @if ($tx->status === 'requested' || ($tx->status === 'pending' && ! $tx->job_msg_id))
                                    <button type="button" wire:click="openAction({{ $tx->id }}, 'cancel')" title="Cancel" class="w-9 h-9 @3xl:w-8 @3xl:h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500"><i class="bx bx-x text-lg"></i></button>
                                @endif
                            @endcan
                            @if ($save)
                                <button type="button" wire:click="{{ $save[0] }}({{ $tx->id }})" class="@3xl:hidden ml-auto py-2 text-xs font-medium text-indigo-600" title="{{ $save[2] }}">{{ $save[1] }}</button>
                            @endif
                            <button type="button" wire:click="openDetail({{ $tx->id }})" title="Details" class="hidden @3xl:inline-flex w-8 h-8 items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600"><i class="bx bx-show text-lg"></i></button>
                        </div>
                    </div>

                    @if ($tx->needsCheck())
                        <p class="mt-1 text-xs text-red-600 @3xl:pl-[3.25rem]"><i class="bx bx-error"></i> <b>Don't pay yet.</b> {{ $tx->shownText($tx->flag_reason) }}. Check balance on the wallet (*247#).</p>
                    @endif
                    @if ($tx->status_reason && in_array($tx->status, ['pending', 'processing', 'review', 'failed', 'cancelled'], true))
                        <p class="mt-1 text-xs {{ match ($tx->status) { 'pending' => 'text-gray-400', 'processing' => 'text-indigo-500', default => 'text-orange-600' } }} @3xl:pl-[3.25rem]">
                            @if ($tx->status === 'processing' && str_contains($tx->status_reason, 'running')) <i class="bx bx-loader-alt bx-spin"></i> @endif{{ $tx->shownText($tx->status_reason) }}
                        </p>
                    @endif
                    {{-- In Bangla: what it means / what to do. Waiting ones only when staff must act (a repeat, after the PIN …). --}}
                    @php $guide = $tx->guide(); @endphp
                    @if ($guide && ! ($tx->status === 'waiting' && in_array($guide['key'], ['underprocess', 'no_clear'], true)))
                        @include('livewire.admin.transactions.partials.guide-box', ['guide' => $guide, 'compact' => true, 'class' => '@3xl:pl-[3.25rem]'])
                    @endif
                </div>
            @empty
                <div class="px-5 py-16 text-center">
                    <i class="bx {{ $tabs[$tab][1] }} text-4xl text-gray-300"></i>
                    <p class="text-sm text-gray-400 mt-2">Nothing here.</p>
                </div>
            @endforelse
        </div>
    </div>
    </div>

    {{-- ── Always on screen: cash outs · wallet SMS · balances ── --}}
    <aside class="flex flex-col gap-3 min-h-0">
        <div x-data="{ flash: false }" x-on:pos-new-cashout.window="flash = true; beep(); setTimeout(() => beep(), 350); setTimeout(() => flash = false, 6000)"
            :class="flash ? 'ring-4 ring-emerald-300 border-emerald-400' : 'border-gray-200'"
            class="xl:flex-[3] min-h-0 flex flex-col bg-white rounded-2xl shadow-sm border overflow-hidden transition">
            <div class="shrink-0 flex items-center gap-2 px-4 py-2.5 border-b border-gray-100 bg-emerald-50/60">
                <i class="bx bx-down-arrow-circle text-xl text-emerald-600"></i>
                <h3 class="text-sm font-semibold text-gray-800">Cash out received</h3>
                @if ($counts['cashout'])
                    <span class="px-2 rounded-full text-xs font-semibold bg-emerald-600 text-white">{{ $counts['cashout'] }}</span>
                @endif
                <span class="ml-auto text-sm font-bold text-emerald-700">{{ $tk($stats['unsettled']) }}</span>
                @can('transaction.manage')
                    <button type="button" wire:click="openMoneyIn" title="Money came but no SMS? Add it by hand" class="w-7 h-7 inline-flex items-center justify-center rounded-lg text-emerald-700 hover:bg-white"><i class="bx bx-plus"></i></button>
                    <button type="button" wire:click="$dispatch('open-screenshot')" title="Done on the wallet app (no SMS)? Add it from a screenshot" class="w-7 h-7 inline-flex items-center justify-center rounded-lg text-indigo-600 hover:bg-white"><i class="bx bx-image-add"></i></button>
                @endcan
                <button type="button" wire:click="openDrawer('cashout')" title="Open full list" class="w-7 h-7 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-white hover:text-emerald-700"><i class="bx bx-expand-alt"></i></button>
            </div>
            <div class="flex-1 min-h-0 max-h-80 xl:max-h-none overflow-y-auto divide-y divide-gray-100">
                @forelse ($cashOuts as $co)
                    @include('livewire.admin.transactions.partials.side-cashout', ['co' => $co])
                @empty
                    <p class="px-4 py-6 text-center text-xs text-gray-400">No cash out waiting.</p>
                @endforelse
            </div>
        </div>

        @if (in_array('sms', $drawers, true))
        <div x-data="{ flash: false }" x-on:pos-new-sms.window="flash = true; if ($event.detail.attention) beep(); if ($event.detail.fake) { setTimeout(() => beep(), 300); setTimeout(() => beep(), 600); } setTimeout(() => flash = false, 6000)"
            :class="flash ? 'ring-4 ring-sky-200 border-sky-400' : 'border-gray-200'"
            class="xl:flex-[2] min-h-0 flex flex-col bg-white rounded-2xl shadow-sm border overflow-hidden transition">
            <div class="shrink-0 flex items-center gap-2 px-4 py-2.5 border-b border-gray-100">
                <i class="bx bx-message-square-detail text-xl text-sky-600"></i>
                <h3 class="text-sm font-semibold text-gray-800">Wallet SMS today</h3>
                @if ($attention)
                    <span class="ml-auto px-2 rounded-full text-xs font-semibold bg-orange-500 text-white" title="Not picked up or doubtful — check these">{{ $attention }} check</span>
                @endif
                <button type="button" wire:click="openDrawer('sms')" title="Open full list" class="{{ $attention ? '' : 'ml-auto' }} w-7 h-7 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-sky-700"><i class="bx bx-expand-alt"></i></button>
            </div>
            <div class="flex-1 min-h-0 max-h-80 xl:max-h-none overflow-y-auto divide-y divide-gray-100">
                @forelse ($walletSms as $sms)
                    @include('livewire.admin.transactions.partials.side-sms', ['sms' => $sms])
                @empty
                    <p class="px-4 py-6 text-center text-xs text-gray-400">No wallet SMS today.</p>
                @endforelse
            </div>
        </div>

        @endif

        @include('livewire.admin.transactions.partials.shared-proofs', ['shared' => $shared])

        @include('livewire.admin.transactions.partials.balance-gaps', ['gaps' => $gaps])

        {{-- Balances: compact, all at a glance --}}
        @if (in_array('balance', $drawers, true))
        <div class="shrink-0 bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
            <button type="button" wire:click="openDrawer('balance')" class="w-full flex items-center gap-2 px-4 py-2.5 border-b border-gray-100 hover:bg-gray-50 text-left">
                <i class="bx bx-wallet text-xl text-indigo-600"></i>
                <h3 class="text-sm font-semibold text-gray-800">Wallet balance</h3>
                <span class="ml-auto text-sm font-bold text-indigo-700">{{ $tk($balanceTotal) }}</span>
                <i class="bx bx-expand-alt text-gray-400"></i>
            </button>
            <div class="grid grid-cols-2 gap-px bg-gray-100 max-h-44 overflow-y-auto">
                @forelse ($balances as $acc)
                    @php $stale = ! $acc->balance_updated_at || $acc->balance_updated_at->lt(now()->subHours(6)); @endphp
                    @php $full = $acc->limitRows->firstWhere('full', true); @endphp
                    <div wire:key="cb-{{ $acc->id }}" class="relative bg-white flex items-center gap-2 px-3 py-2 min-w-0" title="{{ $acc->service?->name }} · {{ $acc->sim?->agentDevice?->nickname }}{{ $acc->sim?->slot ? ' · SIM ' . $acc->sim->slot : '' }}{{ ($acc->account_number ?? $acc->sim?->msisdn) ? ' · ' . ($acc->account_number ?? $acc->sim?->msisdn) : '' }}{{ $full ? ' · ' . $full['label'] . ' limit reached' : '' }}">
                        @if ($full) <span class="absolute top-1 right-1 w-2 h-2 rounded-full bg-red-500" title="{{ $full['label'] }} limit reached"></span> @endif
                        @if ($acc->service?->logoUrl())
                            <img src="{{ $acc->service->logoUrl() }}" alt="" class="w-7 h-7 rounded-md object-contain shrink-0">
                        @else
                            <span class="w-7 h-7 rounded-md bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0"><i class="bx bx-wallet text-sm"></i></span>
                        @endif
                        <span class="min-w-0">
                            <span class="block text-[11px] text-gray-500 truncate">{{ $acc->service?->name }}</span>
                            <span class="block text-sm font-bold leading-tight {{ $acc->balance === null ? 'text-gray-300' : 'text-gray-900' }}">{{ $acc->balance === null ? '—' : $tk($acc->balance) }}</span>
                            <span class="block text-[10px] {{ $stale ? 'text-amber-500' : 'text-gray-400' }}">{{ $acc->balance_updated_at ? $acc->balance_updated_at->diffForHumans(null, true, true) . ' ago' : 'never' }}</span>
                        </span>
                    </div>
                @empty
                    <p class="col-span-2 bg-white px-4 py-4 text-center text-xs text-gray-400">No wallet account set up.</p>
                @endforelse
            </div>
        </div>
        @endif
    </aside>
    </div>


    {{-- ── Quick view drawer: cash outs / wallet SMS / balances ── --}}
    <div x-cloak x-data="{ open: @entangle('drawer').live }" x-show="open !== ''" @keydown.escape.window="open = ''" class="fixed inset-0 z-40" role="dialog">
        <div x-show="open !== ''" x-transition.opacity @click="open = ''" class="absolute inset-0 bg-black/40"></div>
        <div x-show="open !== ''" x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
            x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
            class="absolute right-0 top-0 h-full w-full max-w-md bg-white shadow-2xl flex flex-col">
            <div class="flex items-center gap-1 px-3 py-3 border-b border-gray-100">
                @foreach (['cashout' => ['Cash out', 'bx-down-arrow-circle', $counts['cashout']], 'sms' => ['SMS', 'bx-message-square-detail', $attention], 'balance' => ['Balance', 'bx-wallet', 0], 'gaps' => ['Gaps', 'bx-error', $gaps->count()]] as $key => [$label, $icon, $badge])
                    @continue(! in_array($key, $drawers, true))
                    <button type="button" wire:click="openDrawer('{{ $key }}')"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg {{ $drawer === $key ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100' }}">
                        <i class="bx {{ $icon }}"></i> {{ $label }}
                        @if ($badge) <span class="px-1.5 rounded-full text-xs {{ $drawer === $key ? 'bg-white/20' : ($key === 'sms' ? 'bg-orange-500 text-white' : ($key === 'gaps' ? 'bg-amber-500 text-white' : 'bg-emerald-600 text-white')) }}">{{ $badge }}</span> @endif
                    </button>
                @endforeach
                <button type="button" @click="open = ''" class="ml-auto w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-2xl"></i></button>
            </div>

            <div class="flex-1 overflow-y-auto">
                @if ($drawer === 'cashout')
                    <div class="flex items-center justify-between gap-2 px-4 py-2.5 bg-emerald-50/60 text-sm">
                        <span class="font-semibold text-gray-700">Waiting ({{ $counts['cashout'] }})</span>
                        @can('transaction.manage')
                            <button type="button" wire:click="openMoneyIn" class="ml-auto inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-emerald-700 bg-white border border-emerald-200 rounded-lg hover:bg-emerald-50"><i class="bx bx-plus"></i> No SMS? Add by hand</button>
                        @endcan
                        <span class="font-bold text-emerald-700">{{ $tk($stats['unsettled']) }}</span>
                    </div>
                    <div class="divide-y divide-gray-100">
                        @forelse ($drawerData['waiting'] as $co)
                            @include('livewire.admin.transactions.partials.side-cashout', ['co' => $co, 'kp' => 'd'])
                        @empty
                            <p class="px-4 py-8 text-center text-sm text-gray-400">No cash out waiting.</p>
                        @endforelse
                    </div>
                    @if ($drawerData['closed']->count())
                        <p class="px-4 py-2.5 bg-gray-50 text-sm font-semibold text-gray-500">Done today · {{ $tk($drawerData['closed']->where('status', 'settled')->sum(fn ($c) => (float) $c->amount)) }}</p>
                        <div class="divide-y divide-gray-100">
                            @foreach ($drawerData['closed'] as $co)
                                <button type="button" wire:key="dco-{{ $co->id }}" wire:click="openDetail({{ $co->id }})" class="w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-gray-50">
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-sm font-semibold {{ $co->status === 'settled' ? 'text-gray-800' : 'text-gray-400 line-through' }}">+{{ $tk($co->amount) }} <span class="font-mono font-normal text-xs text-gray-500">{{ $co->shownNumber() }}</span></span>
                                        <span class="block text-[11px] text-gray-400 truncate">{{ $co->title() }} · {{ local_time($co->created_at)?->format('h:i A') }}{{ $co->profile?->display_name && ! $co->hidesNumber() ? ' · ' . $co->profile->display_name : '' }}</span>
                                    </span>
                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::statusColor($co->status) }}">{{ \App\Models\Transaction::statusLabel($co->status) }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                @elseif ($drawer === 'sms')
                    <div class="flex gap-1 px-4 py-2.5 border-b border-gray-100">
                        @foreach (['all' => 'All', 'check' => 'Check', 'fake' => 'Fake', 'money' => 'Money in / confirmed'] as $key => $label)
                            <button type="button" wire:click="$set('smsFilter', '{{ $key }}')"
                                class="px-2.5 py-1 text-xs font-medium rounded-lg {{ $smsFilter === $key ? 'bg-sky-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                    <div class="divide-y divide-gray-100">
                        @forelse ($drawerData['sms'] as $sms)
                            @include('livewire.admin.transactions.partials.side-sms', ['sms' => $sms, 'full' => true, 'kp' => 'd'])
                        @empty
                            <p class="px-4 py-8 text-center text-sm text-gray-400">No wallet SMS today.</p>
                        @endforelse
                    </div>
                @elseif ($drawer === 'balance')
                    <div class="flex items-center justify-between px-4 py-3 bg-indigo-50/60">
                        <span class="text-sm font-semibold text-gray-700">All wallets</span>
                        <span class="text-lg font-bold text-indigo-700">{{ $tk($balanceTotal) }}</span>
                    </div>
                    @forelse ($balances->groupBy('service_id') as $accounts)
                        <div class="flex items-center justify-between px-4 py-2 bg-gray-50 text-xs font-semibold text-gray-500">
                            <span>{{ $accounts->first()->service?->name }} · {{ $accounts->count() }} {{ \Illuminate\Support\Str::plural('account', $accounts->count()) }}</span>
                            <span>{{ $tk($accounts->sum(fn ($a) => (float) $a->balance)) }}</span>
                        </div>
                        <div class="divide-y divide-gray-100">
                            @foreach ($accounts as $acc)
                                @include('livewire.admin.transactions.partials.side-balance', ['acc' => $acc, 'kp' => 'd', 'canSet' => auth()->user()->can('transaction.manage')])
                            @endforeach
                        </div>
                    @empty
                        <p class="px-4 py-8 text-center text-sm text-gray-400">No wallet account set up.</p>
                    @endforelse
                @elseif ($drawer === 'gaps')
                    <div class="px-4 py-2.5 bg-amber-50/70 text-xs text-amber-800" lang="bn">
                        SMS ছাড়া টাকা নড়েছে (অ্যাপে করা লেনদেন?)। রসিদ / স্ক্রিনশট বা পরে আসা SMS একটা একটা করে যোগ হয়, সব পাওয়া গেলে মিটে যায়।
                    </div>
                    <p class="px-4 py-2.5 bg-gray-50 text-sm font-semibold text-gray-600">Open ({{ $drawerData['open']->count() }})</p>
                    <div class="divide-y divide-gray-100">
                        @forelse ($drawerData['open'] as $gap)
                            @include('livewire.admin.transactions.partials.gap-row', ['gap' => $gap, 'kp' => 'd', 'full' => true])
                        @empty
                            <p class="px-4 py-8 text-center text-sm text-gray-400">Every balance adds up.</p>
                        @endforelse
                    </div>
                    @if ($drawerData['sorted']->count())
                        <p class="px-4 py-2.5 bg-gray-50 text-sm font-semibold text-gray-500">Sorted lately</p>
                        <div class="divide-y divide-gray-100">
                            @foreach ($drawerData['sorted'] as $gap)
                                <div wire:key="dgs-{{ $gap->id }}" class="px-4 py-2.5 text-xs text-gray-600" lang="bn">
                                    <p class="text-gray-800"><b>{{ $gap->account?->service?->name }}</b> · {{ \App\Services\Transactions\TransactionService::accountLabel($gap->account) }}
                                        <span class="text-gray-400">· {{ local_time($gap->created_at)?->format('d M, h:i A') }}</span></p>
                                    @if ($gap->status === 'done')
                                        <p class="mt-0.5 text-emerald-700"><i class="bx bx-check-circle"></i> ব্যালেন্স মিলেছে{{ $gap->real_balance !== null ? ' — ৳' . number_format((float) $gap->real_balance, 2) : '' }}</p>
                                    @else
                                        <p class="mt-0.5"><span class="text-emerald-700"><i class="bx bx-check-circle"></i> মিটেছে</span> · ৳{{ number_format(abs((float) $gap->gap), 2) }} {{ (float) $gap->gap < 0 ? 'কম' : 'বেশি' }} ছিল
                                            @if ($gap->explained_note) · {{ \Illuminate\Support\Str::limit($gap->explained_note, 90) }} @endif
                                            @if ($gap->explainedBy) · {{ $gap->explainedBy->name }} @endif</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
        </div>
    </div>

    @can('transaction.manage')
        <livewire:admin.transactions.offers />
    @endcan

    {{-- ── Add request: step 1 service → 2 number → 3 amount → 4 confirm ── --}}
    <div x-cloak x-data="{ open: @entangle('addModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        @php
            $addTile = $tiles->firstWhere('id', (int) $addActionId);
            $stepNames = [1 => 'Service', 2 => 'Number', 3 => 'Amount', 4 => 'Confirm'];
        @endphp
        <div class="w-full max-w-md max-h-[92vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center gap-2 px-4 py-3 border-b border-gray-100">
                @if ($addStep > 1)
                    <button wire:click="addBack" type="button" title="Back" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-500 hover:bg-gray-100"><i class="bx bx-arrow-back text-xl"></i></button>
                @endif
                <h2 class="flex-1 text-base font-semibold text-gray-900">Add request</h2>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
            </div>

            {{-- Steps --}}
            <div class="flex items-center gap-1 px-5 pt-4">
                @foreach ($stepNames as $n => $name)
                    <div class="flex-1">
                        <div class="h-1 rounded-full {{ $n <= $addStep ? 'bg-indigo-600' : 'bg-gray-200' }}"></div>
                        <p class="mt-1 text-[11px] {{ $n === $addStep ? 'text-indigo-600 font-semibold' : 'text-gray-400' }}">{{ $n }}. {{ $name }}</p>
                    </div>
                @endforeach
            </div>

            <form wire:submit.prevent="submitAdd" class="px-5 py-4 space-y-4" autocomplete="off">
                {{-- Selected service (steps 2–4) --}}
                @if ($addStep > 1 && $addTile)
                    <button type="button" wire:click="$set('addStep', 1)" class="w-full flex items-center gap-3 rounded-xl border border-gray-200 px-3 py-2 text-left hover:border-indigo-300">
                        @if ($addTile->logoUrl())
                            <img src="{{ $addTile->logoUrl() }}" alt="" class="w-9 h-9 object-contain">
                        @else
                            <span class="w-9 h-9 rounded-lg bg-indigo-100 text-indigo-700 flex items-center justify-center font-semibold">{{ mb_substr($addTile->product->name, 0, 1) }}</span>
                        @endif
                        <span class="flex-1 min-w-0">
                            <span class="block text-base font-semibold text-gray-800 truncate">{{ $addTile->product->name }}</span>
                        </span>
                        <span class="text-xs text-indigo-600">Change</span>
                    </button>
                @endif

                @if ($addStep > 1 && $addOffer)
                    <div class="flex items-start gap-2 rounded-xl border border-indigo-200 bg-indigo-50 px-3 py-2">
                        <i class="bx bx-purchase-tag mt-0.5 text-indigo-600"></i>
                        <p class="min-w-0 flex-1 break-words text-sm text-gray-800"><b>Offer:</b> {{ $addOffer['text'] }}</p>
                        <button type="button" wire:click="dropOffer" class="shrink-0 text-xs text-gray-500 hover:text-red-600">Remove</button>
                    </div>
                @endif

                @if ($addStep === 1)
                    <div>
                        <p class="text-lg font-semibold text-gray-800 mb-3">Choose a service</p>
                        <div class="grid grid-cols-3 gap-3">
                            @forelse ($tiles as $tile)
                                <button type="button" wire:key="tile-{{ $tile->id }}" wire:click="addPick({{ $tile->id }})"
                                    class="flex flex-col items-center gap-1.5 rounded-xl border p-3 text-center transition {{ (string) $tile->id === $addActionId ? 'border-indigo-500 ring-2 ring-indigo-200 bg-indigo-50' : 'border-gray-200 hover:border-indigo-300 hover:bg-indigo-50/40' }}">
                                    @if ($tile->logoUrl())
                                        <img src="{{ $tile->logoUrl() }}" alt="" class="w-12 h-12 object-contain">
                                    @else
                                        <span class="w-12 h-12 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center text-lg font-semibold">{{ mb_substr($tile->product->name, 0, 1) }}</span>
                                    @endif
                                    <span class="text-sm font-semibold text-gray-800 leading-tight">{{ $tile->product->name }}</span>
                                </button>
                            @empty
                                <p class="col-span-full text-sm text-amber-600">No service is set up yet. Wallets → a wallet → add an action and choose "Does which service?".</p>
                            @endforelse
                        </div>
                        @error('addActionId') <p class="text-xs text-red-500 mt-2">{{ $message }}</p> @enderror
                    </div>
                @elseif ($addStep === 2)
                    <div class="space-y-3">
                        <select wire:model="addAccountType" class="{{ $input }}">
                            <option value="">Account type —</option>
                            @foreach ($addTile?->product?->accountTypeOptions() ?? \App\Models\Transaction::ACCOUNT_TYPES as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @php $addProduct = $addTile?->product; @endphp
                        <div>
                            <label class="block text-lg font-semibold text-gray-800 mb-2">
                                {{ $addProduct?->numberLabel() ?? 'Number' }}
                                @if ($addProduct?->number_length) <span class="text-sm font-normal text-gray-400">({{ $addProduct->number_length }} digits)</span> @endif
                            </label>
                            <div class="relative">
                                <input wire:model.live.debounce.250ms="addNumber" type="search" placeholder="{{ $addProduct?->numberPlaceholder() ?? '01XXXXXXXXX' }}" maxlength="60" name="pos_target_number"
                                    autocomplete="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other" x-init="$nextTick(() => $el.focus())"
                                    class="w-full rounded-xl border-2 border-gray-300 pl-4 pr-10 py-3 text-2xl font-mono tracking-wider focus:border-indigo-500 focus:ring-0">
                                <i wire:loading.delay wire:target="addNumber" class="bx bx-loader-alt bx-spin absolute right-3 top-1/2 -translate-y-1/2 text-xl text-gray-400"></i>
                            </div>
                            <p class="text-[11px] text-gray-400 mt-1">Number — or a name / nickname (Rasel, 1st meter, mother) to find a saved one.</p>
                            @error('addNumber') <p class="text-sm text-red-500 mt-1">{{ $message }}</p> @enderror

                            {{-- Saved numbers, own phones, numbers used before --}}
                            @if (($add['suggest'] ?? collect())->isNotEmpty())
                                <div class="mt-2 rounded-xl border border-gray-200 divide-y divide-gray-100 max-h-60 overflow-y-auto">
                                    @foreach ($add['suggest'] as $row)
                                        <button type="button" wire:key="sg-{{ $row['key'] }}" wire:click="pickSuggestion('{{ $row['key'] }}')"
                                            class="w-full flex items-center gap-3 px-3 py-2 text-left hover:bg-indigo-50">
                                            <i class="bx {{ ($row['unsaved'] ?? false) ? 'bx-history text-gray-400' : ($row['account_id'] ? 'bx-bookmark text-indigo-500' : 'bx-user text-emerald-500') }} text-lg"></i>
                                            <span class="min-w-0 flex-1">
                                                <span class="block text-sm"><span class="font-mono font-semibold text-gray-900">{{ $row['number'] }}</span> <span class="text-gray-600">{{ $row['title'] }}</span></span>
                                                <span class="block text-xs text-gray-400 truncate">{{ $row['sub'] }}</span>
                                            </span>
                                            @if ($row['unsaved'] ?? false)
                                                <span class="shrink-0 text-[10px] px-1.5 rounded bg-gray-100 text-gray-500">not saved</span>
                                            @endif
                                            @if ($loop->first && ! ($row['unsaved'] ?? false) && $add['suggest']->reject(fn ($r) => $r['unsaved'] ?? false)->count() === 1)
                                                <span class="shrink-0 text-[10px] text-gray-400">Enter</span>
                                            @endif
                                        </button>
                                    @endforeach
                                </div>
                            @endif

                            {{-- Nothing typed yet: numbers of this service lately --}}
                            @if (($add['recent'] ?? collect())->isNotEmpty())
                                <p class="mt-3 mb-1 text-xs font-medium text-gray-500"><i class="bx bx-history"></i> Recent</p>
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ($add['recent'] as $r)
                                        <button type="button" wire:key="rc-{{ $loop->index }}" wire:click="pickRecent('{{ $r['number'] }}')"
                                            class="text-left px-2.5 py-1.5 rounded-lg border {{ $r['profile_id'] ? 'border-indigo-100 bg-indigo-50/50' : 'border-gray-200 bg-white' }} hover:border-indigo-400">
                                            <span class="block font-mono text-sm text-gray-800">{{ $r['number'] }}</span>
                                            <span class="block text-[11px] text-gray-500 max-w-[11rem] truncate">{{ collect([$r['title'], $r['profile_name'] ?: 'not saved', '৳' . number_format((float) $r['amount'], 2)])->filter()->implode(' · ') }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        @if ($addProduct?->asksContact())
                            <div>
                                <label class="block text-sm font-semibold text-gray-700 mb-1.5">
                                    {{ $addProduct->contactLabel() }}
                                    <span class="font-normal text-gray-400">({{ $addProduct->contactDigits() }} digits)</span>
                                    @unless ($addProduct->contactRequired()) <span class="font-normal text-gray-400">(optional)</span> @endunless
                                </label>
                                <input wire:model="addContact" type="tel" inputmode="numeric" placeholder="{{ $addProduct->contactPlaceholder() }}" maxlength="{{ $addProduct->contactDigits() + 3 }}" autocomplete="off" data-lpignore="true" data-1p-ignore
                                    class="w-full rounded-xl border-2 border-gray-300 px-4 py-2.5 text-xl font-mono tracking-wider focus:border-indigo-500 focus:ring-0">
                                @error('addContact') <p class="text-sm text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>
                @elseif ($addStep === 3)
                    <div class="space-y-3">
                        <div>
                            <label class="block text-lg font-semibold text-gray-800 mb-2">Enter amount</label>
                            <div class="relative">
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-2xl text-gray-400">৳</span>
                                <input wire:model="addAmount" type="number" inputmode="decimal" min="1" step="0.01" placeholder="100" name="pos_amount"
                                    autocomplete="off" x-init="$nextTick(() => $el.focus())"
                                    class="w-full rounded-xl border-2 border-gray-300 pl-10 pr-4 py-3 text-2xl font-semibold focus:border-indigo-500 focus:ring-0">
                            </div>
                            @error('addAmount') <p class="text-sm text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        @if (! $addOffer && in_array((int) $addActionId, $offerTiles, true))
                            <button type="button" @click="open = false; $dispatch('open-offers', { action: {{ (int) $addActionId }}, number: $wire.addNumber, amount: String($wire.addAmount ?? '') })"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100">
                                <i class="bx bx-purchase-tag"></i> See offers for this number
                            </button>
                        @endif
                        @if ($addTile?->product?->quick_amounts)
                            <div class="flex gap-1.5 overflow-x-auto pb-1 [scrollbar-width:none]">
                                @foreach ($addTile->product->quickAmounts() as $q)
                                    @php $v = \App\Models\Product::amountText($q['amount']); @endphp
                                    <button type="button" wire:click="$set('addAmount', '{{ $v }}')" title="{{ $q['label'] }}"
                                        class="shrink-0 px-3 py-1.5 rounded-lg border border-indigo-100 bg-indigo-50/60 text-sm text-indigo-700 hover:border-indigo-400">
                                        <b>৳{{ number_format((float) $v, 2) }}</b>@if ($q['label']) <span class="text-xs text-gray-500">· {{ $q['label'] }}</span> @endif
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        @if (! empty($add['amounts']))
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="text-xs text-gray-400"><i class="bx bx-history"></i> Last:</span>
                                @foreach ($add['amounts'] as $a)
                                    @php $v = \App\Models\Product::amountText($a); @endphp
                                    <button type="button" wire:click="$set('addAmount', '{{ $v }}')" class="px-2.5 py-1 rounded-lg border border-gray-200 bg-white text-sm text-gray-700 hover:border-indigo-400">৳{{ number_format((float) $v, 2) }}</button>
                                @endforeach
                            </div>
                        @endif
                        @if ($add['customer'] ?? null)
                            <div class="flex items-center gap-2 rounded-xl border border-indigo-100 bg-indigo-50/50 px-3 py-2">
                                <i class="bx bx-user text-indigo-500"></i>
                                <span class="min-w-0 flex-1 text-sm text-gray-800 truncate">{{ $add['customer']->display_name }} @if ($addSaveLabel !== '') <span class="text-xs text-gray-500">· {{ $addSaveLabel }}</span> @endif</span>
                                @if (abs($add['balance']) >= 0.01)
                                    <span class="text-[11px] font-semibold px-1.5 py-0.5 rounded {{ $add['balance'] > 0 ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700' }}">{{ $add['balance'] > 0 ? 'Baki' : 'Advance' }} ৳{{ number_format(abs($add['balance']), 2) }}</span>
                                @endif
                                <button type="button" wire:click="clearAddCustomer" title="Not this customer" class="w-6 h-6 rounded-full text-gray-400 hover:bg-white hover:text-gray-600"><i class="bx bx-x"></i></button>
                            </div>
                            <input wire:model="addNote" type="text" placeholder="Note (optional)" autocomplete="off" class="{{ $input }}">
                        @else
                            <div class="grid grid-cols-2 gap-2">
                                <div class="relative">
                                    <input wire:model.live.debounce.300ms="addCustomerName" type="text" placeholder="Customer name (optional)" autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $input }}">
                                    @if (($add['people'] ?? collect())->isNotEmpty())
                                        <div class="absolute z-20 mt-1 w-full rounded-xl border border-gray-200 bg-white shadow-lg divide-y divide-gray-100">
                                            @foreach ($add['people'] as $c)
                                                <button type="button" wire:key="ap-{{ $c->id }}" wire:click="pickAddCustomer({{ $c->id }})" class="w-full text-left px-3 py-1.5 hover:bg-indigo-50">
                                                    <span class="block text-sm text-gray-800">{{ $c->display_name }}</span>
                                                    <span class="block text-[11px] text-gray-400 font-mono">{{ $c->phone }}</span>
                                                </button>
                                            @endforeach
                                        </div>
                                    @endif
                                    @error('addCustomerName') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                </div>
                                <input wire:model="addNote" type="text" placeholder="Note (optional)" autocomplete="off" class="{{ $input }}">
                            </div>
                        @endif
                    </div>
                @else
                    {{-- Confirm: big number + amount --}}
                    <div class="rounded-2xl bg-gray-50 border border-gray-200 px-4 py-5 text-center">
                        <p class="text-xs uppercase tracking-wide text-gray-400">Number</p>
                        <p class="text-3xl sm:text-4xl font-bold font-mono tracking-wider text-gray-900 break-all">{{ $addNumber }}</p>
                        @if ($addAccountType)
                            <p class="text-sm text-gray-500 mt-0.5">{{ \App\Models\Transaction::ACCOUNT_TYPES[$addAccountType] ?? $addAccountType }}</p>
                        @endif
                        @if ($addContact !== '')
                            <p class="text-sm text-gray-500 mt-1">{{ $addTile?->product?->contactLabel() }}: <span class="font-mono font-semibold text-gray-700">{{ $addContact }}</span></p>
                        @endif
                        <div class="my-4 border-t border-dashed border-gray-300"></div>
                        <p class="text-xs uppercase tracking-wide text-gray-400">Amount</p>
                        <p class="text-4xl sm:text-5xl font-bold text-indigo-600">{{ $tk($addAmount) }}</p>
                        @if ($addCustomerName || $addNote || $addSaveLabel !== '')
                            <p class="text-xs text-gray-500 mt-3">{{ collect([$addCustomerName, ($add['saved'] ?? null)?->label ?? null, $addNote])->filter()->join(' · ') }}</p>
                        @endif
                    </div>
                    @error('addNumber') <p class="text-sm text-red-500 text-center">{{ $message }}</p> @enderror

                    @if ($add['numberLimit'] ?? null)
                        <p class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-700"><i class="bx bx-tachometer"></i> {{ $add['numberLimit'] }}</p>
                    @endif
                    @if ($add['twin'] ?? null)
                        <p class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-700">
                            <i class="bx bx-error"></i> Same number and amount {{ local_time($add['twin']->created_at)?->diffForHumans() }}
                            ({{ $add['twin']->reference }} · {{ \App\Models\Transaction::statusLabel($add['twin']->status) }}). Sending twice?
                        </p>
                    @endif

                    {{-- Save the number under the customer with a nickname --}}
                    @if ($add['saved'] ?? null)
                        <p class="text-xs text-gray-500 text-center"><i class="bx bx-bookmark text-indigo-500"></i> Saved for {{ $add['customer']->display_name }}{{ $add['saved']->label ? ' as "' . $add['saved']->label . '"' : '' }}</p>
                    @elseif (($add['customer'] ?? null) || trim($addCustomerName) !== '')
                        <div class="rounded-xl border border-gray-200 p-3 space-y-2">
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input wire:model.live="addSaveNumber" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                Save this number for <b>{{ ($add['customer'] ?? null)?->display_name ?? $addCustomerName }}</b>
                                @unless ($add['customer'] ?? null) <span class="text-xs text-gray-400">(new customer)</span> @endunless
                            </label>
                            @if ($addSaveNumber)
                                <div class="grid grid-cols-2 gap-2">
                                    <input wire:model="addSaveLabel" type="text" placeholder="Nickname (1st meter, Rasel)" autocomplete="off" class="{{ $input }} !py-2">
                                    <select wire:model="addSaveRelation" class="{{ $input }} !py-2">
                                        @foreach (\App\Models\CustomerAccount::RELATIONS as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                                    </select>
                                </div>
                            @endif
                        </div>
                    @endif

                    @can('transaction.manage')
                        <div class="rounded-xl border border-gray-200 p-3 space-y-3">
                            <label class="flex items-center gap-2 text-sm font-medium text-gray-700">
                                <input wire:model.live="addSendNow" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Send now
                            </label>
                            @if ($addSendNow)
                                @if (is_numeric($addAmount) && $addTile?->product)
                                    @include('livewire.admin.transactions.partials.charge-input', ['model' => 'addCharged', 'amount' => (float) $addAmount, 'suggested' => $addTile->product->chargeFor((float) $addAmount)])
                                @endif
                                @include('livewire.admin.transactions.partials.payment-choice', ['model' => 'addPayment'])
                                <input wire:model="addPin" type="text" inputmode="numeric" autocomplete="off" data-lpignore="true" data-1p-ignore maxlength="6" placeholder="Action PIN"
                                    style="-webkit-text-security: disc" x-init="$nextTick(() => $el.focus())"
                                    class="{{ $input }} text-center font-mono text-lg tracking-[0.5em]">
                            @endif
                        </div>
                    @endcan
                @endif

                {{-- Footer --}}
                @if ($addStep > 1)
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button wire:click="addBack" type="button" class="px-4 py-3 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-xl hover:bg-gray-50">
                            <i class="bx bx-chevron-left"></i> Back
                        </button>
                        @if ($addStep < 4)
                            <button type="submit" class="px-4 py-3 text-sm font-semibold text-white bg-indigo-600 rounded-xl hover:bg-indigo-700">
                                Next <i class="bx bx-chevron-right"></i>
                            </button>
                        @else
                            <button type="submit" wire:loading.attr="disabled" class="px-4 py-3 text-base font-semibold text-white bg-emerald-600 rounded-xl hover:bg-emerald-700 disabled:opacity-60 inline-flex items-center justify-center gap-1.5">
                                <i class="bx bx-check-circle"></i> Confirm
                            </button>
                        @endif
                    </div>
                @endif
            </form>
        </div>
    </div>

    {{-- ── PIN-protected action ── Opens with the cursor in the PIN (or the field that must be typed first: data-act-focus);
         Enter confirms. The PIN bar sticks to the bottom, so the amount stays in view. --}}
    <div x-cloak x-data="{
            open: @entangle('actModal'),
            toField() {
                setTimeout(() => {
                    const el = this.$root.querySelector('[data-act-focus]');
                    if (this.open && el) { el.focus({ preventScroll: true }); el.select(); }
                }, 60);
            },
        }" x-init="$watch('open', on => on && toField())" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-sm max-h-[92vh] overflow-y-auto bg-white rounded-2xl shadow-2xl">
            @if ($act)
                @php
                    $titles = ['send' => 'Send', 'settle' => 'Settle cash out', 'paid' => 'Due paid', 'cancel' => 'Cancel request', 'resolve' => 'Resolve', 'retry' => 'Send again', 'verify' => 'Checked — money is there', 'fake' => 'Fake SMS — no money came', 'done' => 'Done on the wallet app', 'fee' => 'Fee the wallet took'];
                @endphp
                <div class="px-6 pt-5 pb-3 text-center">
                    <p class="text-sm text-gray-500">{{ $titles[$actType] ?? '' }}</p>
                    <p class="text-base font-semibold text-gray-900 mt-0.5">{{ $act->title() }}</p>
                    <p class="text-2xl font-bold mt-1 {{ $act->direction === '+' ? 'text-emerald-600' : 'text-gray-900' }}">{{ $tk($act->amount) }}</p>
                    <p class="text-sm font-mono text-gray-600">{{ $actType === 'settle' && ! $askNumber ? $act->customer_number : $act->shownNumber() }}</p>
                    @if ($actType === 'settle') <p class="text-xs text-gray-400">Received {{ local_time($act->created_at)?->format('d M, h:i A') }}</p> @endif
                </div>
                @if ($askNumber)
                <form wire:key="act-said-{{ $act->id }}" wire:submit.prevent="checkSaid" class="px-6 pb-5 space-y-3">
                    <p class="text-sm text-gray-600 text-center">Ask the customer for the number they sent from. The last 3 digits or the full number.</p>
                    <div>
                        <input wire:model="actSaid" type="text" inputmode="numeric" autocomplete="off" data-lpignore="true" data-1p-ignore maxlength="16" placeholder="Last 3 digits" data-act-focus x-init="toField()"
                            class="{{ $input }} text-center font-mono text-lg">
                        @error('actSaid') <p class="text-xs text-red-500 mt-1 text-center">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button @click="open = false" type="button" class="px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="checkSaid" class="px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Check number</button>
                    </div>
                </form>
                @else
                <form wire:key="act-form" wire:submit.prevent="confirmAction" class="px-6 pb-5 space-y-3">
                    @if ($actType === 'settle' && $actMatchedId === $act->id)
                        <p class="rounded-lg bg-emerald-50 border border-emerald-200 px-3 py-2 text-sm text-center font-medium text-emerald-700"><i class="bx bx-check"></i> Number matches</p>
                    @endif
                    @if (in_array($actType, ['send', 'done'], true) && ($actOwn ?? null))
                        <div class="rounded-lg bg-indigo-50 border border-indigo-200 px-3 py-2.5 text-xs text-indigo-800 space-y-0.5">
                            <p class="font-semibold text-sm"><i class="bx bx-transfer-alt"></i> Own transfer</p>
                            <p>{{ $act->customer_number }} is our own SIM ({{ \App\Services\Transactions\TransactionService::accountLabel($actOwn) }}).</p>
                            <p>Not a sale: no customer pays, the cash drawer doesn't change.</p>
                        </div>
                    @elseif (in_array($actType, ['send', 'done'], true))
                        @include('livewire.admin.transactions.partials.charge-input', ['model' => 'actCharged', 'amount' => $act->amount, 'suggested' => $act->product?->chargeFor((float) $act->amount) ?? $act->amount])
                        @include('livewire.admin.transactions.partials.payment-choice', ['model' => 'actPayment'])
                    @endif
                    @if (in_array($actType, ['send', 'done', 'fee'], true))
                        <div class="flex items-center gap-2">
                            <label class="text-xs font-medium text-gray-500 whitespace-nowrap">Fee we pay (৳)</label>
                            <input wire:model="actFee" type="text" inputmode="decimal" autocomplete="off" placeholder="—" @if ($actType === 'fee') data-act-focus x-init="toField()" @endif class="{{ $input }} !py-1.5 text-center font-semibold">
                            <button type="button" wire:click="$set('actFee', '0')" class="shrink-0 px-2.5 py-1.5 text-xs font-medium rounded-lg border border-emerald-300 bg-emerald-50 text-emerald-700 hover:bg-emerald-100" title="Wallet offer: no fee this time">Free</button>
                        </div>
                        <p class="-mt-2 text-[11px] text-gray-400">
                            @if ($actType === 'send') Expected — the SMS / balance shows the real one. @else Final — nothing changes it later. @endif
                            Offer (first ones free, priyo number)? Tap <b>Free</b>.
                        </p>
                    @endif
                    @if ($actType === 'send' && $act->action?->usesVar('reference'))
                        <div class="flex items-center gap-2">
                            <label class="text-xs font-medium text-gray-500 whitespace-nowrap">Reference</label>
                            <input wire:model="actReference" type="text" maxlength="50" autocomplete="off" placeholder="blank = 1" class="{{ $input }} !py-1.5">
                        </div>
                        <p class="-mt-2 text-[11px] text-gray-400">What the wallet shows as Reference. Left blank, the script's default goes.</p>
                    @endif
                    @if (in_array($actType, ['send', 'retry'], true) && ($actSims ?? collect())->isNotEmpty())
                        @include('livewire.admin.transactions.partials.run-on', ['model' => 'actRunOn', 'selected' => $actRunOn, 'rows' => $actSims, 'walletName' => $act->wallet?->name])
                    @endif
                    @if ($actNumberLimit ?? null)
                        <p class="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-700"><i class="bx bx-tachometer"></i> {{ $actNumberLimit }}</p>
                    @endif
                    @if (in_array($actType, ['send', 'done'], true) && ! ($actOwn ?? null))
                        @include('livewire.admin.transactions.partials.customer-picker', ['hint' => 'Their khata: Due is added to what they owe. The number is saved under them.'])
                        @if (! $actCustomer)
                            <p x-data x-show="$wire.actPayment === 'due'" x-cloak class="-mt-2 text-xs text-amber-600"><i class="bx bx-info-circle"></i> Due with no customer stays out of any khata — pick who owes it.</p>
                        @endif
                    @endif
                    @if ($actType === 'send')
                        <button type="button" wire:click="switchToDone" class="w-full text-xs text-gray-500 hover:text-indigo-600 underline">Already done on the wallet app? (no phone, no SMS)</button>
                    @endif
                    @if ($actType === 'done')
                        <div class="grid grid-cols-2 gap-2">
                            <select wire:model="actAccountId" class="{{ $input }} col-span-2">
                                <option value="">Which of our accounts did it?</option>
                                @foreach ($actAccounts as $acc)
                                    <option value="{{ $acc->id }}">{{ \App\Services\Transactions\TransactionService::accountLabel($acc) }}{{ $acc->balance !== null && in_array('balance', $drawers, true) ? ' · ' . $tk($acc->balance) : '' }}</option>
                                @endforeach
                            </select>
                            <input wire:model="actTrx" type="text" placeholder="TrxID (optional)" autocomplete="off" class="{{ $input }} col-span-2 font-mono uppercase">
                        </div>
                        <p class="text-xs text-gray-500">Marked <b>successful</b>. The fee is the action's usual fee; the account's balance goes down by amount + fee.</p>
                    @endif
                    @if ($actType === 'settle')
                        @include('livewire.admin.transactions.partials.charge-input', ['model' => 'actCharged', 'amount' => $act->amount, 'suggested' => $act->product?->payoutFor((float) $act->amount) ?? $act->amount, 'in' => true])
                    @endif
                    @if ($actType === 'resolve')
                        <div class="grid grid-cols-2 gap-2">
                            <label class="cursor-pointer">
                                <input wire:model="actStatus" type="radio" value="successful" class="peer sr-only">
                                <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-emerald-500 peer-checked:bg-emerald-50 peer-checked:text-emerald-700">Successful</span>
                            </label>
                            <label class="cursor-pointer">
                                <input wire:model="actStatus" type="radio" value="failed" class="peer sr-only">
                                <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-red-500 peer-checked:bg-red-50 peer-checked:text-red-700">Failed</span>
                            </label>
                        </div>
                        @if ($act->status_reason) <p class="text-xs text-orange-600">{{ $act->shownText($act->status_reason) }}</p> @endif
                        @include('livewire.admin.transactions.partials.guide-box', ['guide' => $act->guide()])
                        @if ($act->response) <p class="text-xs text-gray-500 bg-gray-50 rounded-lg p-2 whitespace-pre-line">{{ $act->response }}</p> @endif
                    @endif
                    @if ($actType === 'retry')
                        <div class="rounded-lg bg-amber-50 border border-amber-100 p-3 text-xs text-amber-800 space-y-1">
                            <p><i class="bx bx-error"></i> Send again <b>only if the money did NOT go</b>: check the SIM's wallet ({{ $act->action?->ussd_code ?: 'USSD / app' }}) or its SMS first. Otherwise it is sent twice.</p>
                            @if ($act->status_reason) <p class="text-gray-600">{{ $act->shownText($act->status_reason) }}</p> @endif
                        </div>
                        @include('livewire.admin.transactions.partials.guide-box', ['guide' => $act->guide()])
                        @if ($act->ask_screen)
                            @php $actOptions = \App\Support\UssdMenu::options($act->ask_screen); @endphp
                            <div class="rounded-lg border border-gray-200 p-3 space-y-2">
                                <p class="text-xs font-medium text-gray-700">The phone showed this list last time. Which option should it press? <span class="font-normal text-gray-400">(optional)</span></p>
                                @if ($actOptions)
                                    <div class="max-h-48 space-y-1 overflow-y-auto">
                                        @foreach (['' => 'Ask me when the list comes'] + $actOptions as $number => $text)
                                            <label class="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
                                                <input wire:model="actOption" type="radio" value="{{ $number }}" class="mt-0.5">
                                                <span class="min-w-0 break-words">@if ($number !== '') <b>{{ $number }}.</b> @endif {{ $text }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                @else
                                    <p class="max-h-40 overflow-y-auto whitespace-pre-line rounded bg-gray-50 p-2 text-xs text-gray-600">{{ $act->ask_screen }}</p>
                                    <input wire:model="actOption" type="text" inputmode="numeric" maxlength="12" autocomplete="off" placeholder="Option number (blank = ask me)" class="{{ $input }}">
                                @endif
                            </div>
                        @endif
                        <p class="text-xs text-gray-500">It goes to any ready phone / SIM, as a new job.</p>
                    @endif
                    @if ($actType === 'settle')
                        @include('livewire.admin.transactions.partials.customer-picker')
                    @endif
                    @if (in_array($actType, ['verify', 'fake'], true))
                        <div class="rounded-lg bg-red-50 border border-red-100 p-3 text-xs text-red-700 space-y-1">
                            <p><i class="bx bx-error"></i> {{ $act->shownText($act->flag_reason) }}</p>
                            @if ($actType === 'verify')
                                <p class="text-gray-600">Dial <b>*247#</b> (or the wallet app) on that SIM and see the money really came. Only then confirm.</p>
                            @endif
                        </div>
                    @endif
                    @if (in_array($actType, ['cancel', 'resolve', 'fake', 'fee'], true))
                        <input wire:model="actNote" type="text" placeholder="Note (optional)" class="{{ $input }}">
                    @endif
                    @if ($actType === 'cancel' && $act->payment_status === 'paid')
                        <p class="text-xs text-amber-600">It was paid — it will be marked <b>refunded</b>.</p>
                    @endif
                    <div wire:key="act-pin-{{ $actType }}" class="sticky bottom-0 z-10 -mx-6 -mb-5 space-y-3 border-t border-gray-100 bg-white px-6 pt-3 pb-5">
                    <div>
                        <input wire:model="actPin" type="text" inputmode="numeric" autocomplete="off" data-lpignore="true" data-1p-ignore maxlength="6" placeholder="Action PIN" style="-webkit-text-security: disc"
                            @if ($actType !== 'fee') data-act-focus x-init="toField()" @endif
                            class="{{ $input }} text-center font-mono text-lg tracking-[0.5em]">
                        @error('actPin') <p class="text-xs text-red-500 mt-1 text-center">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button @click="open = false" type="button" class="px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                        <button type="submit" class="px-4 py-2.5 text-sm font-medium text-white rounded-lg {{ in_array($actType, ['cancel', 'fake'], true) ? 'bg-red-600 hover:bg-red-700' : 'bg-indigo-600 hover:bg-indigo-700' }}">{{ $actType === 'settle' ? 'Confirm cash out' : 'Confirm' }}</button>
                    </div>
                    </div>
                </form>
                @endif
            @endif
        </div>
    </div>


    {{-- ── Save a request's number under a customer (any status) ── --}}
    <div x-cloak x-data="{ open: @entangle('numModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-60 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-md max-h-[92vh] overflow-y-auto bg-white rounded-2xl shadow-2xl">
            @if ($numModal && ($numTx = \App\Models\Transaction::with('product')->find($numId)))
                <div class="px-6 pt-5 pb-2">
                    <h2 class="text-base font-semibold text-gray-900">Save number to a customer</h2>
                    <p class="text-sm mt-1"><span class="font-mono font-semibold text-gray-800">{{ $numTx->shownNumber() }}</span>
                        <span class="text-gray-400">· {{ $numTx->product?->name }}</span></p>
                    <p class="text-xs text-gray-500 mt-0.5">Next time it comes up by itself for them (POS and the customer panel). @if (! $numTx->profile_id) This request goes under them too.@endif</p>
                </div>
                <form wire:submit.prevent="saveNumber" class="px-6 pb-5 space-y-3">
                    @include('livewire.admin.transactions.partials.customer-picker', ['hint' => 'Not found? Add them with +.'])
                    @error('actProfileId') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1">Whose number</label>
                            <select wire:model.live="numRelation" class="{{ $input }}">
                                @foreach (\App\Models\CustomerAccount::RELATIONS as $k => $label)
                                    <option value="{{ $k }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1">Their name (optional)</label>
                            <input wire:model="numHolder" type="text" placeholder="{{ $numRelation === 'self' ? '' : 'e.g. Rasel' }}" autocomplete="off" class="{{ $input }}">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Nickname (optional)</label>
                        <input wire:model="numLabel" type="text" placeholder="e.g. 1st meter, shop bKash" autocomplete="off" class="{{ $input }}">
                    </div>
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button @click="open = false" type="button" class="px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                        <button type="submit" class="px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"><i class="bx bx-bookmark-plus"></i> Save number</button>
                    </div>
                </form>
            @endif
        </div>
    </div>

    {{-- ── Edit a request (before a phone runs it) ── --}}
    <div x-cloak x-data="{ open: @entangle('editModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-lg max-h-[92vh] overflow-y-auto bg-white rounded-2xl shadow-2xl">
            @if ($edit)
                @php $ep = $edit['action']?->product; @endphp
                <div class="flex items-center gap-3 px-6 py-4 border-b border-gray-100 sticky top-0 bg-white z-10">
                    <i class="bx bx-edit text-xl text-indigo-600"></i>
                    <div class="flex-1 min-w-0">
                        <h2 class="text-base font-semibold text-gray-900">Edit request</h2>
                        <p class="text-xs text-gray-400 font-mono">{{ $edit['tx']?->reference }} · {{ \App\Models\Transaction::statusLabel((string) $edit['tx']?->status) }}</p>
                    </div>
                    <button type="button" @click="open = false" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
                </div>
                <form wire:submit.prevent="saveEdit" class="px-6 py-5 space-y-4">
                    {{-- Service: change operator, Agent cashout ↔ Cash in, another wallet … --}}
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">Service</label>
                        <select wire:model.live="editActionId" class="{{ $input }}">
                            @foreach ($edit['actions'] as $a)
                                <option value="{{ $a->id }}">{{ $a->product?->name }} — {{ $a->service?->name }}{{ $a->name && $a->name !== $a->product?->name ? ' · ' . $a->name : '' }}</option>
                            @endforeach
                        </select>
                        @if ($ep && count($ep->accountTypeOptions()) > 1)
                            <div class="flex flex-wrap gap-1.5 mt-2">
                                @foreach ($ep->accountTypeOptions() as $value => $label)
                                    <label class="cursor-pointer">
                                        <input wire:model="editAccountType" type="radio" value="{{ $value }}" class="peer sr-only">
                                        <span class="block px-3 py-1 rounded-full border border-gray-300 text-xs font-medium text-gray-600 peer-checked:border-blue-600 peer-checked:bg-blue-600 peer-checked:text-white">{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-xs font-medium text-gray-500 mb-1">{{ $ep?->numberLabel() ?? 'Number' }}</label>
                            <input wire:model="editNumber" type="tel" inputmode="numeric" placeholder="{{ $ep?->numberPlaceholder() ?? '01XXXXXXXXX' }}" autocomplete="off" data-lpignore="true" data-1p-ignore
                                class="{{ $input }} font-mono text-base">
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-xs font-medium text-gray-500 mb-1">Amount</label>
                            <input wire:model="editAmount" type="text" inputmode="decimal" autocomplete="off" class="{{ $input }} text-base font-semibold">
                        </div>
                        @if ($ep?->asksContact())
                            <div class="col-span-2 sm:col-span-1">
                                <label class="block text-xs font-medium text-gray-500 mb-1">{{ $ep->contactLabel() }} {{ $ep->contactRequired() ? '' : '(optional)' }}</label>
                                <input wire:model="editContact" type="tel" inputmode="numeric" placeholder="{{ $ep->contactPlaceholder() }}" autocomplete="off" class="{{ $input }} font-mono">
                            </div>
                        @endif
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-xs font-medium text-gray-500 mb-1">Customer name (optional)</label>
                            <input wire:model="editCustomerName" type="text" autocomplete="off" class="{{ $input }}">
                        </div>
                    </div>

                    @include('livewire.admin.transactions.partials.customer-picker', ['hint' => 'Wrong person? Change it — their khata moves with it.'])

                    {{-- Which of our SIMs runs it --}}
                    @include('livewire.admin.transactions.partials.run-on', ['model' => 'editAccountId', 'selected' => $editAccountId, 'rows' => $edit['accounts'], 'walletName' => $edit['action']?->service?->name])

                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">Note (optional)</label>
                        <input wire:model="editNote" type="text" class="{{ $input }}">
                    </div>

                    @if ($edit['tx'] && $edit['tx']->status !== 'requested')
                        <div>
                            <input wire:model="editPin" type="text" inputmode="numeric" autocomplete="off" data-lpignore="true" data-1p-ignore maxlength="6" placeholder="Action PIN" style="-webkit-text-security: disc"
                                class="{{ $input }} text-center font-mono text-lg tracking-[0.5em]">
                        </div>
                    @endif
                    @error('editPin') <p class="text-sm text-red-500 text-center">{{ $message }}</p> @enderror

                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button @click="open = false" type="button" class="px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                        <button type="submit" class="px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save changes</button>
                    </div>
                </form>
            @endif
        </div>
    </div>

    {{-- ── Money in by hand (no SMS came) ── --}}
    <div x-cloak x-data="{ open: @entangle('miModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-sm max-h-[92vh] overflow-y-auto bg-white rounded-2xl shadow-2xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">Money came in — no SMS</h2>
                <p class="text-xs text-gray-500 mt-0.5">Sent from the wallet app, or the SMS is lost. Check it on the app first. If the SMS comes later, it joins this entry.</p>
            </div>
            <form wire:submit.prevent="saveMoneyIn" class="px-6 pb-5 space-y-3">
                <select wire:model="miAccountId" class="{{ $input }}">
                    @foreach ($balances as $acc)
                        <option value="{{ $acc->id }}">{{ $acc->service?->name }} · {{ \App\Services\Transactions\TransactionService::accountLabel($acc) }}{{ $acc->account_kind ? ' · ' . (\App\Models\AgentSimService::KINDS[$acc->account_kind] ?? '') : '' }}</option>
                    @endforeach
                </select>
                <input wire:model="miAmount" type="text" inputmode="decimal" placeholder="Amount (৳)" autocomplete="off" class="{{ $input }} text-lg font-bold text-center">
                <input wire:model="miNumber" type="tel" inputmode="numeric" placeholder="From number (optional)" autocomplete="off" class="{{ $input }} font-mono">
                <input wire:model="miTrx" type="text" placeholder="TrxID (optional)" autocomplete="off" class="{{ $input }} font-mono uppercase">
                <input wire:model="miNote" type="text" placeholder="Note (optional)" class="{{ $input }}">
                <input wire:model="miPin" type="text" inputmode="numeric" autocomplete="off" data-lpignore="true" data-1p-ignore maxlength="6" placeholder="Action PIN" style="-webkit-text-security: disc"
                    class="{{ $input }} text-center font-mono text-lg tracking-[0.5em]">
                @error('miPin') <p class="text-xs text-red-500 text-center">{{ $message }}</p> @enderror
                <div class="grid grid-cols-2 gap-2 pt-1">
                    <button @click="open = false" type="button" class="px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                    <button type="submit" class="px-4 py-2.5 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700">Add</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Balance by hand (read on *247# / the app) ── --}}
    <div x-cloak x-data="{ open: @entangle('balModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-sm bg-white rounded-2xl shadow-2xl">
            @if ($balAccount)
                <div class="px-6 pt-5 pb-2 text-center">
                    <p class="text-sm text-gray-500">Set balance</p>
                    <p class="text-base font-semibold text-gray-900">{{ $balAccount->service?->name }}</p>
                    <p class="text-xs text-gray-400">{{ \App\Services\Transactions\TransactionService::accountLabel($balAccount) }}</p>
                </div>
                <form wire:submit.prevent="saveBalance" class="px-6 pb-5 space-y-3">
                    <p class="text-xs text-gray-500 text-center">Dial *247# (or open the app) and type the balance it shows. Use it after using the wallet app, when SMS didn't come.</p>
                    <input wire:model="balValue" type="text" inputmode="decimal" autocomplete="off" class="{{ $input }} text-xl font-bold text-center">
                    <input wire:model="balPin" type="text" inputmode="numeric" autocomplete="off" data-lpignore="true" data-1p-ignore maxlength="6" placeholder="Action PIN" style="-webkit-text-security: disc"
                        class="{{ $input }} text-center font-mono text-lg tracking-[0.5em]">
                    @error('balPin') <p class="text-xs text-red-500 text-center">{{ $message }}</p> @enderror
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button @click="open = false" type="button" class="px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                        <button type="submit" class="px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                    </div>
                </form>
            @endif
        </div>
    </div>

    {{-- ── Details ── --}}
    @include('livewire.admin.transactions.partials.detail', ['withActions' => true, 'live' => ! ($addModal || $actModal || $pinModal || $editModal || $miModal || $balModal || $numModal)])

    {{-- ── Action PIN ── --}}
    <div x-cloak x-data="{ open: @entangle('pinModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-sm bg-white rounded-2xl shadow-2xl">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <h2 class="text-base font-semibold text-gray-900">{{ $hasPin ? 'Change' : 'Set' }} action PIN</h2>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
            </div>
            <form wire:submit.prevent="savePin" class="px-6 py-5 space-y-3">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Your login password</label>
                    <input wire:model="pinPassword" type="password" autocomplete="current-password" class="{{ $input }}">
                    @error('pinPassword') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">New PIN</label>
                        <input wire:model="pinNew" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password" class="{{ $input }} font-mono tracking-widest">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Again</label>
                        <input wire:model="pinConfirm" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password" class="{{ $input }} font-mono tracking-widest">
                    </div>
                </div>
                @error('pinNew') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                <p class="text-xs text-gray-400">4–6 digits. Not your login password — asked before money actions.</p>
                <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                    <button @click="open = false" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save PIN</button>
                </div>
            </form>
        </div>
    </div>
    @can('transaction.manage')
        <livewire:admin.transactions.from-screenshot wire:key="from-screenshot" />
    @endcan
</div>
