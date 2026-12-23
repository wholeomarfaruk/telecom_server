{{-- Balance didn't add up (BalanceChecks): money moved without an SMS, or a doubtful SMS. Needs $gaps. --}}
@if ($gaps->isNotEmpty())
    <div class="shrink-0 bg-white rounded-2xl shadow-sm border border-amber-300 overflow-hidden">
        <div class="flex items-center gap-2 px-4 py-2.5 border-b border-amber-100 bg-amber-50">
            <i class="bx bx-error text-xl text-amber-600"></i>
            <h3 class="text-sm font-semibold text-gray-800">Balance doesn't add up</h3>
            <span class="ml-auto px-2 rounded-full text-xs font-semibold bg-amber-500 text-white">{{ $gaps->count() }}</span>
            <button type="button" wire:click="openDrawer('gaps')" title="Open full list" class="w-7 h-7 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-white hover:text-amber-700"><i class="bx bx-expand-alt"></i></button>
        </div>
        <div class="max-h-60 overflow-y-auto divide-y divide-gray-100">
            @foreach ($gaps as $gap)
                @include('livewire.admin.transactions.partials.gap-row', ['gap' => $gap])
            @endforeach
        </div>
    </div>
@endif
