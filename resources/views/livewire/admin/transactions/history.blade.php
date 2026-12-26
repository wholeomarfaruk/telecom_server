@php
    $noProfit = \App\Services\Shops\Shops::hides('profit');
    $noSim = \App\Services\Shops\Shops::hides('sim');
    $field = 'h-9 text-sm rounded-lg border border-gray-300 bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
@endphp
<div x-data x-init="$store.pageName = { name: 'Transaction History', slug: 'transactions-history' }">

    <div class="grid grid-cols-2 {{ $noProfit ? 'sm:grid-cols-4' : 'sm:grid-cols-5' }} gap-3 mb-5">
        @foreach ([['Transactions', number_format($totals['count']), 'text-gray-800'], ['Money out (successful)', $tk($totals['out']), 'text-gray-900'], ['Money in (cash out)', $tk($totals['in']), 'text-emerald-600'], ['Commission', $tk($totals['commission']), 'text-indigo-600'], ['Due', $tk($totals['due']), 'text-red-500']] as [$label, $value, $color])
            @continue($noProfit && $label === 'Commission')
            <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                <p class="text-xs text-gray-400">{{ $label }}</p>
                <p class="text-lg font-semibold mt-0.5 {{ $color }}">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-2 px-4 py-3 border-b border-gray-100">
            <div class="relative w-full sm:flex-1 sm:min-w-[12rem]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Number, ref, TrxID, name…" class="{{ $field }} w-full pl-9 pr-3">
            </div>
            <select wire:model.live="kind" class="{{ $field }} grow sm:grow-0 max-w-full pl-2.5 pr-8">
                <option value="">In + out</option>
                <option value="request">Requests (out)</option>
                <option value="cash_out_received">Cash outs (in)</option>
            </select>
            <select wire:model.live="status" class="{{ $field }} grow sm:grow-0 max-w-full pl-2.5 pr-8">
                <option value="">All statuses</option>
                @foreach ($statuses as $s)
                    <option value="{{ $s }}">{{ \App\Models\Transaction::statusLabel($s) }}</option>
                @endforeach
            </select>
            <select wire:model.live="payment" class="{{ $field }} grow sm:grow-0 max-w-full pl-2.5 pr-8">
                <option value="">Any payment</option>
                @foreach (['unpaid', 'paid', 'due', 'refunded', 'transfer'] as $p)
                    <option value="{{ $p }}">{{ \App\Models\Transaction::paymentLabel($p) }}</option>
                @endforeach
            </select>
            <select wire:model.live="wallet" class="{{ $field }} grow sm:grow-0 max-w-full pl-2.5 pr-8">
                <option value="">All wallets</option>
                @foreach ($wallets as $w)
                    <option value="{{ $w->id }}">{{ $w->name }}</option>
                @endforeach
            </select>
            <select wire:model.live="product" class="{{ $field }} grow sm:grow-0 max-w-full pl-2.5 pr-8">
                <option value="">All services</option>
                @foreach ($products as $p)
                    <option value="{{ $p->id }}">{{ $p->name }}</option>
                @endforeach
            </select>
            <select wire:model.live="type" class="{{ $field }} grow sm:grow-0 max-w-full pl-2.5 pr-8">
                <option value="">All types</option>
                @if ($actionTypes->isNotEmpty())
                    <optgroup label="Our requests (action)">
                        @foreach ($actionTypes as $t)
                            <option value="a:{{ $t->id }}">{{ $t->code }} — {{ $t->service?->name }} {{ $t->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($ruleTypes->isNotEmpty())
                    <optgroup label="Money in (SMS rule)">
                        @foreach ($ruleTypes as $t)
                            <option value="r:{{ $t->id }}">{{ $t->code }} — {{ $t->wallets->pluck('name')->implode(', ') }} {{ $t->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </select>
            <select wire:model.live="channel" class="{{ $field }} grow sm:grow-0 max-w-full pl-2.5 pr-8">
                <option value="">Any source</option>
                <option value="admin">POS</option>
                <option value="customer">Customer panel</option>
                <option value="sms">SMS</option>
            </select>
            <div class="flex items-center gap-1">
                <input wire:model.live="dateFrom" type="text" placeholder="From" readonly class="flatpickr-only-date {{ $field }} w-[7rem] px-2.5 cursor-pointer">
                <span class="text-xs text-gray-400">–</span>
                <input wire:model.live="dateTo" type="text" placeholder="To" readonly class="flatpickr-only-date {{ $field }} w-[7rem] px-2.5 cursor-pointer">
            </div>
            <button type="button" wire:click="clearFilters" class="text-xs font-medium text-gray-500 hover:text-gray-700">Clear</button>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">
                        <th class="px-4 py-3">Time</th>
                        <th class="px-4 py-3">Service</th>
                        <th class="px-4 py-3">Number</th>
                        <th class="px-4 py-3 text-right">Amount</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">TrxID</th>
                        @unless ($noSim) <th class="px-4 py-3">Phone</th> @endunless
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($rows as $tx)
                        <tr wire:key="h-{{ $tx->id }}" wire:click="openDetail({{ $tx->id }})" class="hover:bg-gray-50/60 cursor-pointer text-sm">
                            <td class="px-4 py-2.5 whitespace-nowrap">
                                <span class="block text-gray-700">{{ local_time($tx->created_at)?->format('d M, h:i A') }}</span>
                                <span class="block text-xs font-mono text-gray-400">{{ $tx->reference }}</span>
                                @if ($showShop && $tx->shop_id)
                                    <span class="inline-block mt-0.5 px-1.5 rounded bg-indigo-50 text-[11px] text-indigo-600">{{ $shopNames[$tx->shop_id] ?? '' }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="block text-gray-800">
                                    {{ $tx->title() }}
                                    @if ($code = $tx->kind === 'cash_out_received' ? $tx->smsRule?->code : $tx->action?->code)
                                        <span class="ml-1 px-1.5 py-0.5 rounded text-[11px] font-mono bg-gray-100 text-gray-500">{{ $code }}</span>
                                    @endif
                                </span>
                                <span class="block text-xs text-gray-400">{{ $tx->channel === 'admin' ? 'POS' : ucfirst($tx->channel) }}{{ $tx->customer_name && ! $tx->hidesNumber() ? ' · ' . $tx->customer_name : '' }}</span>
                            </td>
                            <td class="px-4 py-2.5 font-mono text-gray-700">{{ $tx->shownNumber() ?? '—' }}</td>
                            <td class="px-4 py-2.5 text-right font-semibold whitespace-nowrap {{ $tx->direction === '+' ? 'text-emerald-600' : 'text-gray-900' }}">{{ $tx->direction }}{{ $tk($tx->amount) }}
                                @if ($shopOnly)
                                    @if (! $noProfit && $got = (float) $tx->shopCommissions->sum('amount')) <span class="block text-xs font-normal text-indigo-600" title="Your commission">comm +{{ $tk($got) }}</span> @endif
                                @elseif ($tx->commission !== null && (float) $tx->commission != 0)
                                    <span class="block text-xs font-normal {{ $tx->commission > 0 ? 'text-indigo-600' : 'text-red-500' }}" title="{{ $tx->commission > 0 ? 'Commission' : 'Fee' }}">{{ $tx->commission > 0 ? 'comm +' : 'fee ' }}{{ $tk(abs((float) $tx->commission)) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="flex flex-wrap gap-1">
                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::statusColor($tx->status) }}">{{ \App\Models\Transaction::statusLabel($tx->status) }}</span>
                                    @if ($tx->payment_status && $tx->payment_status !== 'unpaid')
                                        <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::paymentColor($tx->payment_status) }}">{{ \App\Models\Transaction::paymentLabel($tx->payment_status) }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-4 py-2.5 font-mono text-xs text-gray-500">{{ $tx->trx_id ?? '—' }}</td>
                            @unless ($noSim) <td class="px-4 py-2.5 text-xs text-gray-500">{{ $tx->simLabel(' · ') }}</td> @endunless
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-5 py-16 text-center text-sm text-gray-400">No transactions.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($rows->hasPages())
            <div class="px-4 py-3 border-t border-gray-100">{{ $rows->links() }}</div>
        @endif
    </div>

    @include('livewire.admin.transactions.partials.detail', ['withActions' => false])
</div>
