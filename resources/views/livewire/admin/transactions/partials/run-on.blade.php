{{-- Which SIM runs it: Auto or one SIM, with why a SIM can't now. $model / $selected / $rows (ServiceRouter rows + ok) / $walletName --}}
    <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">Run on</label>
        <div class="space-y-1.5">
            <label class="flex items-center gap-2 rounded-lg border px-3 py-2 cursor-pointer {{ $selected === '' ? 'border-indigo-500 bg-indigo-50' : 'border-gray-200' }}">
                <input wire:model.live="{{ $model }}" type="radio" value="" class="text-indigo-600">
                <span class="text-sm font-medium text-gray-700">Auto — best ready SIM</span>
            </label>
            @foreach ($rows as $row)
                @php
                    $acc = $row['account'];
                    // The wallet's number is what staff know; the phone's name only on hover (or when no number is set).
                    $label = \App\Services\Transactions\TransactionService::accountLabel($acc);
                    $number = preg_replace('/^\+?88(?=01)/', '', (string) ($acc->account_number ?: $acc->sim?->msisdn));
                @endphp
                <label wire:key="{{ $model }}-{{ $acc->id }}" class="flex items-start gap-2 rounded-lg border px-3 py-2 cursor-pointer {{ (string) $acc->id === $selected ? 'border-indigo-500 bg-indigo-50' : 'border-gray-200' }}">
                    <input wire:model.live="{{ $model }}" type="radio" value="{{ $acc->id }}" class="mt-0.5 text-indigo-600">
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-2 text-sm font-medium text-gray-800">
                            <span class="w-2 h-2 rounded-full {{ $row['ok'] ? 'bg-emerald-500' : 'bg-red-400' }}"></span>
                            <span class="truncate {{ $number !== '' ? 'font-mono' : '' }}" title="{{ $label }}">{{ $number !== '' ? $number : $label }}</span>
                            @if ($acc->account_kind) <span class="text-[11px] text-gray-400">{{ \App\Models\AgentSimService::KINDS[$acc->account_kind] ?? '' }}</span> @endif
                            <span class="ml-auto text-xs font-semibold text-gray-600">{{ $acc->balance !== null && ! \App\Services\Shops\Shops::hides('balance') ? $tk($acc->balance) : '' }}</span>
                        </span>
                        @unless ($row['ok'])
                            <span class="block text-[11px] text-red-500">{{ \App\Models\Transaction::withoutCommission(implode(' · ', $row['reasons'])) }}</span>
                        @endunless
                        @if (($row['busy'] ?? 0) > 0)
                            <span class="block text-[11px] text-amber-600">Phone busy: {{ $row['busy'] }} {{ \Illuminate\Support\Str::plural('job', $row['busy']) }} on it{{ $row['ok'] ? ' — Auto picks a free phone first; choosing this SIM waits in its line' : '' }}</span>
                        @endif
                    </span>
                </label>
            @endforeach
            @if ($rows->isEmpty())
                <p class="text-xs text-amber-600">No SIM has a {{ $walletName }} account.</p>
            @endif
        </div>
    </div>
