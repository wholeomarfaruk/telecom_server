@php
    // Money in: the other shops don't see from which number (requests they sent themselves they do).
    $smsText = \App\Services\Shops\Shops::numbersHidden() && ! in_array($sms->outcome, ['confirmed', 'no_match', 'unreadable', 'no_rule'], true)
        ? \App\Models\Transaction::withoutNumbers($sms->body) : $sms->body;
    $smsText = \App\Models\Transaction::withoutCommission($smsText);
    $fakeSms = $sms->outcome === 'spoof' || in_array($sms->flag, ['suspicious', 'fake'], true);
    $warn = $fakeSms || in_array($sms->outcome, \App\Livewire\Admin\Transactions\Pos::SMS_ATTENTION, true);
@endphp
<div wire:key="{{ $kp ?? 's' }}-sms-{{ $sms->id }}" class="px-4 py-2.5 {{ $fakeSms ? 'bg-red-50' : ($warn ? 'bg-orange-50/70' : '') }}">
    <div class="flex items-center gap-2 text-[11px]">
        <span class="font-semibold text-gray-700">{{ $sms->sender }}</span>
        @if ($sms->source === 'app') <span class="px-1.5 rounded bg-sky-50 text-sky-700" title="Read from the wallet app's notification ({{ $sms->app_package }})"><i class="bx bx-mobile-alt"></i> App</span> @endif
        @if ($sms->smsRule?->code) <span class="px-1.5 rounded bg-indigo-50 text-indigo-700 font-mono">{{ $sms->smsRule->code }}</span> @endif
        <span class="px-1.5 rounded {{ $fakeSms ? 'bg-red-600 text-white' : ($warn ? 'bg-orange-100 text-orange-700' : 'bg-gray-100 text-gray-500') }}">{{ $sms->flag === 'fake' ? 'Marked fake' : ($sms->flag === 'suspicious' ? 'Check' : (\App\Services\Transactions\SmsTransactions::OUTCOMES[$sms->outcome] ?? $sms->outcome)) }}</span>
        <span class="ml-auto text-gray-400 shrink-0">{{ local_time($sms->received_at)?->format('h:i A') }}</span>
    </div>
    @if ($sms->flag_reason && $sms->flag !== null)
        <p class="mt-1 text-[11px] font-semibold text-red-600 leading-snug"><i class="bx bx-error"></i> {{ \App\Models\Transaction::withoutCommission($sms->flag_reason) }}</p>
    @endif
    <p class="mt-1 text-xs text-gray-600 leading-snug {{ ($full ?? false) ? 'whitespace-pre-line' : 'line-clamp-3' }} break-words" title="{{ $smsText }}">{{ $smsText }}</p>
    <p class="text-[11px] text-gray-400 flex items-center gap-2">
        <span>{{ \App\Services\Shops\Shops::hides('sim') ? '' : $sms->agentDevice?->nickname . ($sms->slot ? ' · SIM ' . $sms->slot : '') }}</span>
        {{-- Done on the wallet app, nothing booked it (no request matched): make the entry from this text. --}}
        @if (in_array($sms->outcome, ['no_match', 'unreadable', 'no_rule'], true) && $sms->flag === null)
            @can('transaction.manage')
                @php $smsAccount = \App\Models\AgentSimService::whereHas('sim', fn ($q) => $q->where('agent_device_id', $sms->agent_device_id)->where('slot', $sms->slot))->whereHas('service', fn ($q) => $q->where('category', 'mobile_banking'))->value('id'); @endphp
                <button type="button" wire:click="$dispatch('open-screenshot', { accountId: {{ $smsAccount ? (int) $smsAccount : 'null' }}, text: @js($sms->body) })" class="ml-auto text-indigo-600 hover:underline">Add as entry</button>
            @endcan
        @endif
    </p>
</div>
