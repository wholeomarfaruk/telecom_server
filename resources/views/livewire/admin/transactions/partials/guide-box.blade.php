{{-- In Bangla: what the answer means and what to do. Needs $guide (ResponseGuide array); $compact for a one-line POS row. --}}
@if (! empty($guide))
    @php
        $calm = in_array($guide['key'], ['underprocess', 'no_clear', 'retrying', 'not_reached', 'no_ready_sim'], true);
        $box = $calm ? 'bg-sky-50 border-sky-100 text-sky-800' : (in_array($guide['key'], ['duplicate', 'after_pin', 'refund', 'review', 'phone_lost', 'no_record', 'no_result', 'no_sms', 'not_confirmed'], true) ? 'bg-amber-50 border-amber-200 text-amber-900' : 'bg-red-50 border-red-100 text-red-800');
    @endphp
    @if ($compact ?? false)
        <p class="mt-1 text-xs leading-snug {{ $calm ? 'text-sky-700' : 'text-red-700' }} {{ $class ?? '' }}" lang="bn"><i class="bx {{ $calm ? 'bx-info-circle' : 'bx-error-circle' }}"></i> <b>{{ $guide['what'] }}</b> {{ $guide['todo'] }}</p>
    @else
        <div class="rounded-lg border p-3 text-sm leading-relaxed text-left {{ $box }} {{ $class ?? '' }}" lang="bn">
            <p><span class="font-semibold">কী হয়েছে:</span> {{ $guide['what'] }}</p>
            <p class="mt-1"><span class="font-semibold">কী করতে হবে:</span> {{ $guide['todo'] }}</p>
        </div>
    @endif
@endif
