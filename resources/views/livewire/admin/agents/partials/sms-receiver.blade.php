{{-- The shop number an SMS arrived on. Clickable = filter by it (not inside another button). --}}
@php $clickable = $clickable ?? true; @endphp
@if ($receiver)
    @if ($clickable)
        <button type="button" wire:click.stop="$set('number', @js($receiver))" title="Received on {{ $receiver }} — show only this number"
            class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-sky-50 text-sky-700 text-xs font-mono font-medium hover:bg-sky-100 shrink-0 whitespace-nowrap">
            <i class="bx bx-sim-card"></i> To {{ $receiver }}
        </button>
    @else
        <span title="Received on {{ $receiver }}"
            class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-sky-50 text-sky-700 text-xs font-mono font-medium shrink-0 whitespace-nowrap">
            <i class="bx bx-sim-card"></i> To {{ $receiver }}
        </span>
    @endif
@else
    <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-red-50 text-red-500 text-xs font-medium shrink-0 whitespace-nowrap" title="The phone didn't say which SIM, or that SIM has no number yet">
        <i class="bx bx-error-circle"></i> Number unknown
    </span>
@endif
