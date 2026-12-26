{{-- Receipts shared from an agent phone (the wallet app's "Share" → Telecom app). Needs $shared. --}}
@if ($shared->isNotEmpty())
    <div class="shrink-0 bg-white rounded-2xl shadow-sm border border-indigo-200 overflow-hidden">
        <div class="flex items-center gap-2 px-4 py-2.5 border-b border-indigo-100 bg-indigo-50">
            <i class="bx bx-share-alt text-xl text-indigo-600"></i>
            <h3 class="text-sm font-semibold text-gray-800">Shared receipts</h3>
            <span class="ml-auto px-2 rounded-full text-xs font-semibold bg-indigo-500 text-white">{{ $shared->count() }}</span>
        </div>
        <div class="max-h-60 overflow-y-auto divide-y divide-gray-100">
            @foreach ($shared as $proof)
                <div wire:key="proof-{{ $proof->id }}" class="flex gap-3 px-4 py-2.5 text-xs">
                    @if ($proof->path)
                        <a href="{{ $proof->url() }}" target="_blank" rel="noopener" class="shrink-0">
                            <img src="{{ $proof->url() }}" alt="" loading="lazy" class="w-10 h-16 object-cover object-top rounded border border-gray-200">
                        </a>
                    @else
                        <span class="shrink-0 w-10 h-16 flex items-center justify-center rounded border border-gray-200 bg-gray-50"><i class="bx bx-message-detail text-lg text-gray-400"></i></span>
                    @endif
                    <div class="min-w-0 flex-1">
                        <p class="text-gray-800">
                            <b>{{ $proof->account?->service?->name ?? 'Wallet ?' }}</b>
                            @if ($proof->account) · {{ \App\Services\Transactions\TransactionService::accountLabel($proof->account) }} @endif
                        </p>
                        <p class="text-gray-400">{{ $proof->device?->nickname ?? 'Phone' }} · {{ local_time($proof->shared_at ?? $proof->created_at)?->format('h:i A') }}</p>
                        @if (($bc = $proof->balanceCheck) && ! \App\Services\Shops\Shops::hides('balance'))
                            <p class="mt-0.5" lang="bn">
                                @if ($bc->status === 'pending')
                                    <span class="text-sky-700"><i class="bx bx-loader-alt bx-spin"></i> ব্যালেন্স চেক হচ্ছে…</span>
                                @elseif ($bc->real_balance !== null)
                                    <span class="text-gray-700">ওয়ালেট ৳{{ number_format((float) $bc->real_balance, 2) }}</span>
                                    @if (\App\Services\Shops\Shops::hides('gaps'))
                                    @elseif (abs((float) $bc->gap) >= 1)
                                        <span class="text-amber-700">· ৳{{ number_format(abs((float) $bc->gap), 2) }} {{ (float) $bc->gap < 0 ? 'কম' : 'বেশি' }} ছিল</span>
                                    @else
                                        <span class="text-emerald-700">· মিলেছে</span>
                                    @endif
                                @else
                                    <span class="text-amber-700">ব্যালেন্স চেক হয়নি</span>
                                @endif
                            </p>
                        @endif
                        @if ($proof->trx_id)
                            <p class="mt-0.5 font-mono text-gray-700">TrxID {{ $proof->trx_id }}</p>
                        @endif
                        @if ($proof->text)
                            <p class="mt-0.5 text-gray-600 truncate" title="{{ $proofText = \App\Models\Transaction::withoutCommission(\App\Services\Shops\Shops::numbersHidden() ? \App\Models\Transaction::withoutNumbers($proof->text) : $proof->text) }}">{{ $proofText }}</p>
                        @endif
                        <div class="mt-1.5 flex flex-wrap gap-1.5">
                            <button type="button" wire:click="$dispatch('open-screenshot', { accountId: {{ $proof->agent_sim_service_id ? (int) $proof->agent_sim_service_id : 'null' }}, proofId: {{ $proof->id }} })"
                                class="inline-flex items-center gap-1 px-2 py-1 font-medium text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg hover:bg-indigo-100"><i class="bx bx-plus"></i> Add entry</button>
                            <button type="button" wire:click="ignoreProof({{ $proof->id }})" wire:confirm="Ignore this receipt (no entry needed)?"
                                class="px-2 py-1 font-medium text-gray-500 bg-white border border-gray-200 rounded-lg hover:bg-gray-50">Ignore</button>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endif
