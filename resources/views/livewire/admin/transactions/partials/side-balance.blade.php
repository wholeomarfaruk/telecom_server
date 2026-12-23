@php $tk = $tk ?? fn ($v) => '৳' . number_format((float) $v, 2); @endphp
@php $stale = ! $acc->balance_updated_at || $acc->balance_updated_at->lt(now()->subHours(6)); @endphp
<div wire:key="{{ $kp ?? 's' }}-bal-{{ $acc->id }}" class="flex items-center gap-3 px-4 py-2.5">
    @if ($acc->service?->logoUrl())
        <img src="{{ $acc->service->logoUrl() }}" alt="" class="w-9 h-9 rounded-lg object-contain bg-white border border-gray-100 shrink-0">
    @else
        <span class="w-9 h-9 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0"><i class="bx bx-wallet"></i></span>
    @endif
    <span class="min-w-0 flex-1">
        <span class="block text-sm font-semibold text-gray-800 truncate">{{ $acc->service?->name }}
            @if ($acc->account_kind) <span class="text-[11px] font-normal text-gray-400">{{ \App\Models\AgentSimService::KINDS[$acc->account_kind] ?? $acc->account_kind }}</span> @endif
        </span>
        <span class="block text-[11px] text-gray-400 truncate">
            {{ $acc->sim?->agentDevice?->nickname }}{{ $acc->sim?->slot ? ' · SIM ' . $acc->sim->slot : '' }}{{ ($acc->account_number ?? $acc->sim?->msisdn) ? ' · ' . ($acc->account_number ?? $acc->sim?->msisdn) : '' }}
        </span>
        @foreach ($acc->limitRows ?? [] as $l)
            <span class="block text-[11px] truncate {{ $l['full'] ? 'text-red-600 font-medium' : 'text-gray-500' }}"
                title="{{ $l['label'] }}: today ৳{{ number_format($l['used']['day'], 2) }} ({{ $l['used']['day_count'] }} tx) · month ৳{{ number_format($l['used']['month'], 2) }} ({{ $l['used']['month_count'] }} tx)">
                <i class="bx bx-tachometer"></i> {{ $l['label'] }}:
                @if ($l['full']) limit reached
                @else
                    {{ collect([$l['left_day'] !== null ? '৳' . number_format($l['left_day'], 2) . ' left today' : null, $l['left_month'] !== null ? '৳' . number_format($l['left_month'], 2) . ' this month' : null,
                        $l['limits']['day_count'] !== null ? ($l['limits']['day_count'] - $l['used']['day_count']) . ' tx left' : null])->filter()->implode(' · ') }}
                @endif
            </span>
        @endforeach
    </span>
    <span class="text-right shrink-0">
        <span class="block text-base font-bold {{ $acc->balance === null ? 'text-gray-300' : 'text-gray-900' }}">{{ $acc->balance === null ? '—' : $tk($acc->balance) }}</span>
        <span class="block text-[11px] {{ $stale ? 'text-amber-500' : 'text-gray-400' }}">{{ $acc->balance_updated_at ? $acc->balance_updated_at->diffForHumans(null, true, true) . ' ago' : 'never' }}</span>
    </span>
    @if (($canSet ?? false) && \App\Services\Transactions\BalanceChecks::actionFor($acc))
        <button type="button" wire:click="checkBalanceNow({{ $acc->id }})" title="Ask the phone for the wallet's real balance (Check balance on USSD)" class="shrink-0 w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-sky-50 hover:text-sky-600"><i class="bx bx-refresh"></i></button>
    @endif
    @if ($canSet ?? false)
        <button type="button" wire:click="openBalance({{ $acc->id }})" title="Set the balance by hand" class="shrink-0 w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600"><i class="bx bx-edit-alt"></i></button>
    @endif
</div>
