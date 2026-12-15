@php
    $fakeSms = $sms->outcome === 'spoof' || in_array($sms->flag, ['suspicious', 'fake'], true);
    $warn = $fakeSms || in_array($sms->outcome, \App\Livewire\Admin\Transactions\Pos::SMS_ATTENTION, true);
@endphp
<div wire:key="{{ $kp ?? 's' }}-sms-{{ $sms->id }}" class="px-4 py-2.5 {{ $fakeSms ? 'bg-red-50' : ($warn ? 'bg-orange-50/70' : '') }}">
    <div class="flex items-center gap-2 text-[11px]">
        <span class="font-semibold text-gray-700">{{ $sms->sender }}</span>
        @if ($sms->smsRule?->code) <span class="px-1.5 rounded bg-indigo-50 text-indigo-700 font-mono">{{ $sms->smsRule->code }}</span> @endif
        <span class="px-1.5 rounded {{ $fakeSms ? 'bg-red-600 text-white' : ($warn ? 'bg-orange-100 text-orange-700' : 'bg-gray-100 text-gray-500') }}">{{ $sms->flag === 'fake' ? 'Marked fake' : ($sms->flag === 'suspicious' ? 'Check' : (\App\Services\Transactions\SmsTransactions::OUTCOMES[$sms->outcome] ?? $sms->outcome)) }}</span>
        <span class="ml-auto text-gray-400 shrink-0">{{ local_time($sms->received_at)?->format('h:i A') }}</span>
    </div>
    @if ($sms->flag_reason && $sms->flag !== null)
        <p class="mt-1 text-[11px] font-semibold text-red-600 leading-snug"><i class="bx bx-error"></i> {{ $sms->flag_reason }}</p>
    @endif
    <p class="mt-1 text-xs text-gray-600 leading-snug {{ ($full ?? false) ? 'whitespace-pre-line' : 'line-clamp-3' }} break-words" title="{{ $sms->body }}">{{ $sms->body }}</p>
    <p class="text-[11px] text-gray-400">{{ $sms->agentDevice?->nickname }}{{ $sms->slot ? ' · SIM ' . $sms->slot : '' }}</p>
</div>
