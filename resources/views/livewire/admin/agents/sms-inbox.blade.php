@php
    $chips = function ($sms) {
        $h = $sms->highlights();
        return [$h['trx'], $h['amounts']];
    };
@endphp
<div x-data x-init="$store.pageName = { name: 'SMS Inbox', slug: 'sms-inbox' }" wire:poll.10s>

    {{-- Stats --}}
    <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
        <div class="grid grid-cols-3 gap-3 w-full sm:w-auto sm:min-w-[28rem]">
            <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                <p class="text-xs text-gray-400">All SMS</p>
                <p class="text-xl font-semibold mt-0.5 text-gray-800">{{ number_format($stats['total']) }}</p>
            </div>
            <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                <p class="text-xs text-gray-400">Today</p>
                <p class="text-xl font-semibold mt-0.5 text-indigo-600">{{ number_format($stats['today']) }}</p>
            </div>
            <button type="button" wire:click="$toggle('unreadOnly')" title="Show only unread"
                class="text-left bg-white rounded-xl border px-4 py-3 transition {{ $unreadOnly ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-400">Unread</p>
                <p class="text-xl font-semibold mt-0.5 text-amber-600">{{ number_format($stats['unread']) }}</p>
            </button>
        </div>
        @if ($stats['unread'])
            <button type="button" wire:click="markAllRead"
                class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-indigo-600 bg-white border border-gray-200 rounded-lg hover:bg-indigo-50">
                <i class="bx bx-check-double"></i> Mark all read
            </button>
        @endif
    </div>

    @php
        $field = 'h-9 text-sm rounded-lg border bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
        $on = 'border-indigo-400 ring-1 ring-indigo-400';
    @endphp
    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">

        {{-- Tabs + filters: one line on large screens, wraps neatly below --}}
        <div class="flex flex-wrap xl:flex-nowrap items-center gap-2 px-4 py-3 border-b border-gray-100">
            <div class="inline-flex shrink-0 rounded-lg bg-gray-100 p-1">
                @foreach (['conversations' => ['Conversations', 'Chats', 'bx-conversation'], 'all' => ['All SMS', 'All', 'bx-list-ul']] as $key => [$label, $short, $icon])
                    <button type="button" wire:click="$set('tab', '{{ $key }}')" title="{{ $label }}"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 text-sm font-medium rounded-md whitespace-nowrap transition {{ $tab === $key ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700' }}">
                        <i class="bx {{ $icon }}"></i>
                        <span class="xl:hidden 2xl:inline">{{ $label }}</span><span class="hidden xl:inline 2xl:hidden">{{ $short }}</span>
                    </button>
                @endforeach
            </div>

            <div class="relative w-full sm:w-auto sm:flex-1 sm:min-w-[12rem] xl:min-w-0">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Search text, TrxID, sender…"
                    class="{{ $field }} w-full pl-9 pr-3 border-gray-300">
            </div>

            <select wire:model.live="number" title="Received on number"
                class="{{ $field }} pl-2.5 pr-8 grow basis-32 sm:flex-none min-w-0 xl:max-w-[10rem] {{ $number !== '' ? $on : 'border-gray-300' }}">
                <option value="">All numbers</option>
                @foreach ($numbers as $n)
                    <option value="{{ $n->receiver }}">{{ $n->receiver }} ({{ $n->total }}{{ $n->unread ? ' · ' . $n->unread . ' new' : '' }})</option>
                @endforeach
            </select>

            <select wire:model.live="sender"
                class="{{ $field }} pl-2.5 pr-8 grow basis-32 sm:flex-none min-w-0 xl:max-w-[8.5rem] {{ $sender !== '' ? $on : 'border-gray-300' }}">
                <option value="">All senders</option>
                @foreach ($senders as $s)
                    <option value="{{ $s }}">{{ $s }}</option>
                @endforeach
            </select>

            <select wire:model.live="phone"
                class="{{ $field }} pl-2.5 pr-8 grow basis-32 sm:flex-none min-w-0 xl:max-w-[8.5rem] {{ $phone !== '' ? $on : 'border-gray-300' }}">
                <option value="">All phones</option>
                @foreach ($phones as $p)
                    <option value="{{ $p->id }}">{{ $p->nickname }}</option>
                @endforeach
            </select>

            <div class="flex items-center gap-1 w-full sm:w-auto shrink-0">
                <div class="relative flex-1 sm:flex-none">
                    <i class="bx bx-calendar absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                    <input wire:model.live="dateFrom" type="text" placeholder="From" readonly
                        class="flatpickr-only-date {{ $field }} w-full sm:w-[7rem] pl-8 pr-2 cursor-pointer {{ $dateFrom ? $on : 'border-gray-300' }}">
                </div>
                <span class="text-xs text-gray-400">–</span>
                <div class="relative flex-1 sm:flex-none">
                    <i class="bx bx-calendar absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                    <input wire:model.live="dateTo" type="text" placeholder="To" readonly
                        class="flatpickr-only-date {{ $field }} w-full sm:w-[7rem] pl-8 pr-2 cursor-pointer {{ $dateTo ? $on : 'border-gray-300' }}">
                </div>
                @if ($dateFrom || $dateTo)
                    <button type="button" wire:click="clearDates" title="All dates"
                        class="w-7 h-7 shrink-0 inline-flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600">
                        <i class="bx bx-x"></i>
                    </button>
                @endif
            </div>
        </div>

        {{-- ── All SMS ── --}}
        @if ($tab === 'all')
            <div class="divide-y divide-gray-100">
                @forelse ($messages as $sms)
                    @php [$trx, $amounts] = $chips($sms); @endphp
                    <div wire:key="sms-{{ $sms->id }}" class="px-5 py-3 hover:bg-gray-50/50 {{ $sms->read_at ? '' : 'bg-indigo-50/30' }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2 text-sm min-w-0">
                                @unless ($sms->read_at) <span class="w-2 h-2 rounded-full bg-indigo-500 shrink-0" title="Unread"></span> @endunless
                                <button type="button" wire:click="openConversation(@js($sms->conversationKey()))" class="font-semibold text-gray-800 hover:text-indigo-600">{{ $sms->sender }}</button>
                                @include('livewire.admin.agents.partials.sms-receiver', ['receiver' => $sms->receiver])
                                <span class="text-xs text-gray-400 truncate">{{ $sms->agentDevice?->nickname }}{{ $sms->slot ? ' · SIM ' . $sms->slot : '' }}</span>
                            </div>
                            <span class="text-xs text-gray-400" title="{{ local_time($sms->received_at)?->format('d M Y, h:i:s A') }}">{{ local_time($sms->received_at)?->format('d M, h:i A') }}</span>
                        </div>
                        <p class="mt-1 text-sm text-gray-600 whitespace-pre-line break-words">{{ $sms->body }}</p>
                        @if ($trx || $amounts || $sms->outcome)
                            <div class="flex flex-wrap gap-1 mt-1.5">
                                @foreach ($trx as $id)
                                    <span class="px-2 py-0.5 rounded text-xs font-mono font-medium bg-emerald-50 text-emerald-700 select-all" title="TrxID">TrxID {{ $id }}</span>
                                @endforeach
                                @foreach ($amounts as $amount)
                                    <span class="px-2 py-0.5 rounded text-xs font-medium bg-amber-50 text-amber-700">৳{{ number_format((float) str_replace(',', '', $amount), 2) }}</span>
                                @endforeach
                                @if ($sms->outcome)
                                    <span class="px-2 py-0.5 rounded text-xs font-medium {{ in_array($sms->outcome, ['money_in', 'confirmed'], true) ? 'bg-indigo-50 text-indigo-700' : 'bg-gray-100 text-gray-500' }}" title="SMS rule">
                                        <i class="bx bx-filter-alt"></i>
                                        @if ($sms->smsRule) <span class="font-mono">{{ $sms->smsRule->code }}</span> · @endif
                                        {{ \App\Services\Transactions\SmsTransactions::OUTCOMES[$sms->outcome] ?? $sms->outcome }}
                                    </span>
                                @endif
                            </div>
                        @endif
                    </div>
                @empty
                    @include('livewire.admin.agents.partials.sms-empty')
                @endforelse
            </div>
            @if ($messages->hasPages())
                <div class="px-5 py-3 border-t border-gray-100">{{ $messages->links() }}</div>
            @endif

        {{-- ── Conversations ── --}}
        @else
            <div class="grid grid-cols-1 md:grid-cols-[minmax(260px,340px)_1fr] min-h-[520px]">

                {{-- List --}}
                <div class="border-r border-gray-100 {{ $thread ? 'hidden md:block' : '' }}">
                    <div class="divide-y divide-gray-100 max-h-[70vh] overflow-y-auto">
                        @forelse ($conversations as $c)
                            @php
                                $key = \App\Models\PhoneSms::makeConversationKey($c->agent_device_id, $c->slot, $c->sender);
                                $last = $lastMessages[$c->last_id] ?? null;
                            @endphp
                            <button type="button" wire:key="conv-{{ md5($key) }}" wire:click="openConversation(@js($key))"
                                class="w-full text-left px-4 py-3 transition {{ $conversation === $key ? 'bg-indigo-50' : 'hover:bg-gray-50' }}">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-sm truncate {{ $c->unread ? 'font-bold text-gray-900' : 'font-medium text-gray-700' }}">{{ $c->sender }}</span>
                                    <span class="text-xs text-gray-400 shrink-0">{{ local_time(\Illuminate\Support\Carbon::parse($c->last_at))?->format('d M, h:i A') }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-2 mt-0.5">
                                    <span class="flex items-center gap-1.5 min-w-0 text-xs">
                                        @include('livewire.admin.agents.partials.sms-receiver', ['receiver' => $c->receiver, 'clickable' => false])
                                        <span class="text-gray-400 truncate">{{ $c->total }} SMS · {{ $phoneNames[$c->agent_device_id] ?? '?' }}</span>
                                    </span>
                                    @if ($c->unread)
                                        <span class="px-1.5 rounded-full text-xs font-medium bg-indigo-500 text-white shrink-0">{{ $c->unread }}</span>
                                    @endif
                                </div>
                                @if ($last)
                                    <p class="text-xs mt-1 truncate {{ $c->unread ? 'text-gray-700' : 'text-gray-400' }}">{{ $last->body }}</p>
                                @endif
                            </button>
                        @empty
                            @include('livewire.admin.agents.partials.sms-empty')
                        @endforelse
                    </div>
                    @if ($conversations->hasPages())
                        <div class="px-4 py-3 border-t border-gray-100">{{ $conversations->links() }}</div>
                    @endif
                </div>

                {{-- Thread --}}
                <div class="flex flex-col {{ $thread ? '' : 'hidden md:flex' }}">
                    @if ($thread)
                        <div class="flex items-center justify-between gap-3 px-5 py-3 border-b border-gray-100">
                            <div class="flex items-center gap-3 min-w-0">
                                <button type="button" wire:click="closeConversation" class="md:hidden w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                                    <i class="bx bx-arrow-back"></i>
                                </button>
                                <span class="w-9 h-9 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center text-sm font-semibold shrink-0">{{ mb_strtoupper(mb_substr($threadInfo['sender'], 0, 1)) }}</span>
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold text-gray-900 truncate">{{ $threadInfo['sender'] }}</p>
                                    <p class="text-xs text-gray-400 truncate flex items-center gap-1.5">
                                        @include('livewire.admin.agents.partials.sms-receiver', ['receiver' => $threadInfo['msisdn']])
                                        @if ($threadInfo['phoneExists'])<a href="{{ route('admin.agents.show', $threadInfo['phoneId']) }}" class="hover:text-indigo-600">{{ $threadInfo['phone'] }}</a>@else{{ $threadInfo['phone'] }} (deleted)@endif{{ $threadInfo['slot'] ? ' · SIM ' . $threadInfo['slot'] : '' }}
                                    </p>
                                </div>
                            </div>
                            <span class="text-xs text-gray-400 shrink-0">{{ $thread->count() }} SMS{{ $thread->count() >= 200 ? ' (latest 200)' : '' }}</span>
                        </div>
                        <div class="flex-1 overflow-y-auto max-h-[62vh] px-5 py-4 space-y-3 bg-gray-50/60"
                            x-data x-init="$el.scrollTop = $el.scrollHeight">
                            @foreach ($thread as $i => $sms)
                                @php
                                    [$trx, $amounts] = $chips($sms);
                                    $day = local_time($sms->received_at)?->format('d M Y');
                                    $prevDay = $i > 0 ? local_time($thread[$i - 1]->received_at)?->format('d M Y') : null;
                                @endphp
                                @if ($day !== $prevDay)
                                    <div class="text-center"><span class="text-xs text-gray-400 bg-white border border-gray-100 rounded-full px-2.5 py-0.5">{{ $day }}</span></div>
                                @endif
                                <div wire:key="t-{{ $sms->id }}" class="max-w-[85%]">
                                    <div class="rounded-2xl rounded-tl-sm bg-white border border-gray-200 px-4 py-2.5 shadow-sm">
                                        <p class="text-sm text-gray-700 whitespace-pre-line break-words">{{ $sms->body }}</p>
                                        @if ($trx || $amounts)
                                            <div class="flex flex-wrap gap-1 mt-1.5">
                                                @foreach ($trx as $id)
                                                    <span class="px-2 py-0.5 rounded text-xs font-mono font-medium bg-emerald-50 text-emerald-700 select-all">TrxID {{ $id }}</span>
                                                @endforeach
                                                @foreach ($amounts as $amount)
                                                    <span class="px-2 py-0.5 rounded text-xs font-medium bg-amber-50 text-amber-700">৳{{ number_format((float) str_replace(',', '', $amount), 2) }}</span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                    <p class="text-[11px] text-gray-400 mt-1 ml-1" title="{{ local_time($sms->received_at)?->format('d M Y, h:i:s A') }}">{{ local_time($sms->received_at)?->format('h:i A') }}</p>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="flex-1 flex flex-col items-center justify-center text-center p-8">
                            <i class="bx bx-conversation text-5xl text-gray-200"></i>
                            <p class="text-sm text-gray-400 mt-2">Choose a conversation</p>
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
