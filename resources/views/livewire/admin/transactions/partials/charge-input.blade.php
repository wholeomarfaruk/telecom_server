{{-- Money with the customer. Needs $model (wire property), $amount, $suggested; $in = money came to us (we give cash). --}}
@php $in = $in ?? false; @endphp
<div x-data="{
        paid: @entangle($model),
        amount: {{ (float) $amount }},
        suggested: {{ (float) $suggested }},
        inbound: {{ $in ? 'true' : 'false' }},
        get charge() {
            const raw = String(this.paid ?? '').replace(/[,৳\s]/g, '');
            const p = raw === '' ? this.suggested : parseFloat(raw);
            if (isNaN(p)) return null;
            return Math.round((this.inbound ? this.amount - p : p - this.amount) * 100) / 100;
        },
    }" class="rounded-xl border border-gray-200 bg-gray-50 p-3">
    <label class="flex items-center justify-between text-xs font-medium text-gray-500 mb-1">
        <span>{{ $in ? 'Cash to give the customer (৳)' : 'Customer pays (৳)' }}</span>
        <span class="text-gray-400">{{ $in ? 'Came in' : 'Send' }} ৳{{ number_format((float) $amount, 2) }}</span>
    </label>
    <input x-model="paid" type="text" inputmode="decimal" autocomplete="off" placeholder="{{ \App\Models\Product::amountText((float) $suggested) }}"
        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-xl font-bold text-center focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
    <p class="mt-1.5 text-xs text-center" :class="charge > 0 ? 'text-emerald-600' : (charge < 0 ? 'text-red-500' : 'text-gray-400')"
        x-text="charge === null ? 'Enter an amount' : (charge > 0 ? (inbound ? 'We keep ৳' : 'Service charge +৳') + charge.toFixed(2) : (charge < 0 ? (inbound ? 'Giving more than came in: −৳' : 'Less than sent: −৳') + Math.abs(charge).toFixed(2) : 'No service charge'))"></p>
</div>
