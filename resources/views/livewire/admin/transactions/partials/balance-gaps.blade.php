{{-- Balance didn't add up (BalanceChecks): money moved without an SMS, or a doubtful SMS. Needs $gaps. --}}
@if ($gaps->isNotEmpty())
    <div class="shrink-0 bg-white rounded-2xl shadow-sm border border-amber-300 overflow-hidden">
        <div class="flex items-center gap-2 px-4 py-2.5 border-b border-amber-100 bg-amber-50">
            <i class="bx bx-error text-xl text-amber-600"></i>
            <h3 class="text-sm font-semibold text-gray-800">Balance doesn't add up</h3>
            <span class="ml-auto px-2 rounded-full text-xs font-semibold bg-amber-500 text-white">{{ $gaps->count() }}</span>
        </div>
        <div class="max-h-60 overflow-y-auto divide-y divide-gray-100">
            @foreach ($gaps as $gap)
                @php
                    $acc = $gap->account;
                    $amount = abs((float) $gap->gap);
                    $left = \App\Services\Transactions\BalanceChecks::remaining($gap);
                    $out = (float) $gap->gap < 0;
                @endphp
                <div wire:key="gap-{{ $gap->id }}" class="px-4 py-2.5 text-xs" lang="bn">
                    <p class="text-gray-800">
                        <b>{{ $acc?->service?->name }}</b> · {{ \App\Services\Transactions\TransactionService::accountLabel($acc) }}
                        <span class="text-gray-400">· {{ local_time($gap->created_at)?->format('h:i A') }}</span>
                    </p>
                    @switch($gap->status)
                        @case('gap')
                            <p class="mt-0.5 text-amber-800">৳{{ number_format($amount, 2) }} {{ $out ? 'বের হয়েছে' : 'এসেছে' }}, কিন্তু SMS আসেনি (অ্যাপে করা?)। ওয়ালেটের আসল ব্যালেন্স মিলেছে ৳{{ number_format((float) $gap->real_balance, 2) }}।</p>
                            @break
                        @case('mismatch')
                            <p class="mt-0.5 text-red-700 font-semibold">ওয়ালেট বলছে ৳{{ number_format((float) $gap->real_balance, 2) }}, SMS বলছে ৳{{ number_format((float) $gap->sms_balance, 2) }} — SMS টা ভুয়া হতে পারে। চেক না করে টাকা দেবেন না।</p>
                            @break
                        @case('pending')
                            <p class="mt-0.5 text-sky-700"><i class="bx bx-loader-alt bx-spin"></i> SMS এর ব্যালেন্স মেলেনি — ফোন ওয়ালেটের আসল ব্যালেন্স চেক করছে…</p>
                            @break
                        @case('failed')
                            <p class="mt-0.5 text-amber-800">ব্যালেন্স চেক হয়নি ({{ \Illuminate\Support\Str::limit((string) $gap->response, 60) }})। আনুমানিক ৳{{ number_format($amount, 2) }} {{ $out ? 'কম' : 'বেশি' }}। *247# এ নিজে দেখে নিন।</p>
                            @break
                        @default
                            <p class="mt-0.5 text-amber-800">আনুমানিক ৳{{ number_format($amount, 2) }} {{ $out ? 'বের হয়েছে' : 'এসেছে' }} SMS ছাড়া। এই ওয়ালেটে অটো ব্যালেন্স চেক (check_balance) চালু নেই — নিজে দেখে নিন।</p>
                    @endswitch
                    @if ((float) $gap->covered > 0)
                        <p class="mt-0.5 text-emerald-700">৳{{ number_format((float) $gap->covered, 2) }} পাওয়া গেছে ({{ \Illuminate\Support\Str::limit((string) $gap->explained_note, 80) }}) — <b>৳{{ number_format($left, 2) }} এখনো বাকি</b></p>
                    @endif
                    @can('transaction.manage')
                        <div class="mt-1.5 flex flex-wrap gap-1.5">
                            @if ($gap->status !== 'mismatch')
                                <button type="button" wire:click="$dispatch('open-screenshot', { accountId: {{ (int) $gap->agent_sim_service_id }}, direction: '{{ $out ? '-' : '+' }}', amount: '{{ \App\Models\Product::amountText($left) }}', checkId: {{ $gap->id }} })"
                                    class="inline-flex items-center gap-1 px-2 py-1 font-medium text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg hover:bg-indigo-100"><i class="bx bx-image-add"></i> Screenshot / add</button>
                            @endif
                            @if (\App\Services\Transactions\BalanceChecks::actionFor($acc ?? new \App\Models\AgentSimService()))
                                <button type="button" wire:click="recheckGap({{ $gap->id }})" class="px-2 py-1 font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50"><i class="bx bx-refresh"></i> Check again</button>
                            @endif
                            <button type="button" wire:click="openBalance({{ (int) $gap->agent_sim_service_id }})" class="px-2 py-1 font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Set balance</button>
                            <button type="button" wire:click="explainGap({{ $gap->id }})" wire:confirm="Mark this as sorted out (nothing to add)?" class="px-2 py-1 font-medium text-gray-500 bg-white border border-gray-200 rounded-lg hover:bg-gray-50">Sorted</button>
                        </div>
                    @endcan
                </div>
            @endforeach
        </div>
    </div>
@endif
