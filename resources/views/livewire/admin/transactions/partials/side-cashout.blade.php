@php $tk = $tk ?? fn ($v) => '৳' . number_format((float) $v, 2); @endphp
<div wire:key="{{ $kp ?? 's' }}-co-{{ $co->id }}" class="{{ $co->needsCheck() ? 'bg-red-50' : '' }}">
<div class="flex items-center gap-3 px-4 py-2.5">
    <button type="button" wire:click="openDetail({{ $co->id }})" class="flex items-center gap-3 min-w-0 flex-1 text-left">
        @if ($co->logoUrl())
            <img src="{{ $co->logoUrl() }}" alt="" class="w-9 h-9 rounded-lg object-contain bg-white border border-gray-100 shrink-0">
        @else
            <span class="w-9 h-9 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0"><i class="bx bx-down-arrow-alt text-xl"></i></span>
        @endif
        <span class="min-w-0">
            <span class="block text-base font-bold text-emerald-600 leading-tight">+{{ $tk($co->amount) }}</span>
            <span class="block text-xs font-mono text-gray-700 truncate">{{ $co->shownNumber() ?? '—' }}</span>
            <span class="block text-[11px] text-gray-500">{{ local_time($co->created_at)?->format($co->created_at->gte(local_today()) ? 'h:i A' : 'd M, h:i A') }}</span>
            <span class="block text-[11px] text-gray-400 truncate">
                {{ $co->title() }}
                @if ($co->commission !== null && ! \App\Services\Shops\Shops::walletProfitHidden()) · <span class="text-emerald-600">+{{ number_format((float) $co->commission, 2) }}</span> @endif
            </span>
        </span>
    </button>
    @can('transaction.manage')
        @if ($co->needsCheck())
            <span class="shrink-0 flex flex-col gap-1">
                <button type="button" wire:click="openAction({{ $co->id }}, 'verify')" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg hover:bg-emerald-100"><i class="bx bx-check-shield"></i> Genuine</button>
                <button type="button" wire:click="openAction({{ $co->id }}, 'fake')" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-semibold text-white bg-red-600 rounded-lg hover:bg-red-700"><i class="bx bx-block"></i> Fake</button>
            </span>
        @else
            <button type="button" wire:click="openAction({{ $co->id }}, 'settle')" class="shrink-0 inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-semibold text-white bg-emerald-600 rounded-lg hover:bg-emerald-700"><i class="bx bx-check"></i> Settle</button>
        @endif
    @endcan
</div>
@if ($co->needsCheck())
    <p class="px-4 pb-2.5 -mt-1 text-[11px] leading-snug text-red-600"><i class="bx bx-error"></i> <b>Don't pay yet.</b> {{ $co->shownText($co->flag_reason) }}. Check balance on the wallet (*247#).</p>
@endif
</div>
