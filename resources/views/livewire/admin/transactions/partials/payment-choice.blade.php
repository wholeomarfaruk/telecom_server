{{-- Paid now / Due (customer pays later). $model = the Livewire property. --}}
<div>
    <label class="block text-xs font-medium text-gray-600 mb-1.5">Payment</label>
    <div class="grid grid-cols-2 gap-2">
        <label class="cursor-pointer">
            <input wire:model="{{ $model }}" type="radio" value="paid" class="peer sr-only">
            <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-emerald-500 peer-checked:bg-emerald-50 peer-checked:text-emerald-700"><i class="bx bx-money"></i> Paid</span>
        </label>
        <label class="cursor-pointer">
            <input wire:model="{{ $model }}" type="radio" value="due" class="peer sr-only">
            <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-red-500 peer-checked:bg-red-50 peer-checked:text-red-600"><i class="bx bx-time-five"></i> Due</span>
        </label>
    </div>
</div>
