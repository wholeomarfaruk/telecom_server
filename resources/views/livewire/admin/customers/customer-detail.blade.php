@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
    $kindIcons = ['mobile' => 'bx-mobile', 'wallet' => 'bx-wallet', 'bill' => 'bx-bulb'];
    $canManage = auth()->user()->can('transaction.manage');
    $canAccounts = auth()->user()->canAny(['profile.edit', 'transaction.manage']);
@endphp
<div x-data x-init="$store.pageName = { name: @js($profile->display_name), slug: 'customers' }">

    <a href="{{ route('admin.customers.index') }}" wire:navigate class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-indigo-600 mb-3">
        <i class="bx bx-arrow-back"></i> Customers
    </a>

    {{-- ── Who · khata balance ── --}}
    <div class="grid lg:grid-cols-3 gap-4 mb-4">
        <div class="lg:col-span-2 bg-white rounded-2xl border border-gray-200 p-4 flex flex-wrap items-center gap-4">
            <span class="w-14 h-14 rounded-full bg-indigo-50 text-indigo-600 flex items-center justify-center text-xl font-semibold shrink-0">{{ mb_strtoupper(mb_substr($profile->display_name, 0, 1)) }}</span>
            <div class="min-w-0 flex-1">
                <p class="text-lg font-semibold text-gray-900 truncate">{{ $profile->display_name }}</p>
                <p class="text-sm text-gray-600">
                    <i class="bx bx-message-rounded-dots text-gray-400"></i>
                    <span class="font-mono">{{ $profile->phone ?: '—' }}</span>
                    <span class="text-xs text-gray-400">primary · SMS go here</span>
                    @if ($profile->alt_phone) <span class="text-xs text-gray-400 ml-2">alt <span class="font-mono">{{ $profile->alt_phone }}</span></span> @endif
                </p>
                @if ($profile->address_line_1 || $profile->notes)
                    <p class="text-xs text-gray-400 truncate">{{ $profile->address_line_1 }} {{ $profile->notes ? '· ' . $profile->notes : '' }}</p>
                @endif
            </div>
            @can('profile.edit')
                <a href="{{ route('admin.profiles.edit', $profile) }}" wire:navigate class="h-9 inline-flex items-center gap-1.5 px-3 rounded-lg border border-gray-200 text-sm text-gray-600 hover:bg-gray-50">
                    <i class="bx bx-edit"></i> Edit
                </a>
            @endcan
            <div class="w-full grid grid-cols-3 gap-2 text-center">
                <div class="rounded-xl bg-gray-50 py-2"><p class="text-[11px] text-gray-400">Done</p><p class="text-sm font-semibold text-gray-800">{{ number_format($totals['count']) }}</p></div>
                <div class="rounded-xl bg-gray-50 py-2"><p class="text-[11px] text-gray-400">Sent · Received</p><p class="text-sm font-semibold text-gray-800">{{ $tk($totals['out']) }} · <span class="text-emerald-600">{{ $tk($totals['in']) }}</span></p></div>
                <div class="rounded-xl bg-gray-50 py-2"><p class="text-[11px] text-gray-400">Our profit</p><p class="text-sm font-semibold text-indigo-600">{{ $tk($totals['profit']) }}</p></div>
            </div>
        </div>

        <div class="bg-white rounded-2xl border p-4 flex flex-col {{ $balance > 0.005 ? 'border-amber-300' : ($balance < -0.005 ? 'border-emerald-300' : 'border-gray-200') }}">
            <p class="text-xs text-gray-400">Khata</p>
            <p class="text-3xl font-bold {{ $balance > 0.005 ? 'text-amber-600' : ($balance < -0.005 ? 'text-emerald-600' : 'text-gray-400') }}">{{ $tk(abs($balance)) }}</p>
            <p class="text-sm text-gray-500">{{ $balance > 0.005 ? 'They owe us (baki)' : ($balance < -0.005 ? 'We owe them (advance)' : 'All clear') }}</p>
            @if ($totals['dues']->isNotEmpty())
                <p class="text-xs text-gray-400 mt-1">{{ $totals['dues']->count() }} due {{ \Illuminate\Support\Str::plural('transaction', $totals['dues']->count()) }} · {{ $tk($totals['dues']->sum(fn ($t) => $t->billAmount())) }}</p>
            @endif
            @if ($canManage)
                <div class="mt-auto pt-3 grid grid-cols-2 gap-2">
                    <button type="button" wire:click="openPay" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-white bg-emerald-600 hover:bg-emerald-700"><i class="bx bx-money"></i> Take payment</button>
                    <button type="button" wire:click="openEntry" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-gray-700 border border-gray-300 hover:bg-gray-50"><i class="bx bx-plus"></i> Entry</button>
                </div>
            @endif
        </div>
    </div>

    <div class="grid lg:grid-cols-3 gap-4 items-start">
        {{-- ── Their numbers ── --}}
        <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
                <p class="text-sm font-semibold text-gray-800">Numbers · wallets · meters</p>
                @if ($canAccounts)
                    <button type="button" wire:click="openAccount" class="w-7 h-7 inline-flex items-center justify-center rounded-full bg-indigo-50 text-indigo-600 hover:bg-indigo-100" title="Add"><i class="bx bx-plus"></i></button>
                @endif
            </div>
            @foreach (\App\Models\CustomerAccount::KINDS as $kind => $kindLabel)
                @if ($accounts->has($kind))
                    <p class="px-4 pt-3 pb-1 text-[11px] font-medium uppercase tracking-wide text-gray-400">{{ $kindLabel }}</p>
                    <div class="divide-y divide-gray-50">
                        @foreach ($accounts[$kind] as $a)
                            @php $primary = $kind !== 'bill' && $profile->phone && substr(preg_replace('/\D+/', '', $profile->phone), -10) === substr($a->number, -10); @endphp
                            <div wire:key="acc-{{ $a->id }}" class="group flex items-center gap-2 px-4 py-2">
                                <i class="bx {{ $kindIcons[$kind] }} text-lg text-gray-400"></i>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm">
                                        <span class="font-mono text-gray-800">{{ $a->number }}</span>
                                        @if ($primary) <span class="text-[10px] px-1 rounded bg-indigo-100 text-indigo-700">SMS</span> @endif
                                    </p>
                                    <p class="text-xs text-gray-400 truncate">
                                        {{ $a->title() }}
                                        · <span class="{{ $a->relation === 'self' ? 'text-gray-500' : 'text-violet-600' }}">{{ $a->relationLabel() }}{{ $a->holder_name ? ' — ' . $a->holder_name : '' }}</span>
                                        {{ $a->label ? '· ' . $a->label : '' }}
                                        @if ($a->use_count) · {{ $a->use_count }}× @endif
                                    </p>
                                </div>
                                @if ($canAccounts)
                                    <div class="flex items-center gap-0.5 opacity-60 group-hover:opacity-100">
                                        @if ($kind !== 'bill' && ! $primary && $a->relation === 'self')
                                            @can('profile.edit')
                                                <button type="button" wire:click="makePrimary({{ $a->id }})" wire:confirm="Send their SMS to {{ $a->number }} from now on?" title="Make primary (SMS go here)" class="w-7 h-7 rounded-lg text-gray-400 hover:bg-gray-100 hover:text-indigo-600"><i class="bx bx-message-rounded-check"></i></button>
                                            @endcan
                                        @endif
                                        <button type="button" wire:click="openAccount({{ $a->id }})" title="Edit" class="w-7 h-7 rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-700"><i class="bx bx-edit-alt"></i></button>
                                        <button type="button" wire:click="deleteAccount({{ $a->id }})" wire:confirm="Remove {{ $a->number }} from this customer? Its transactions stay." title="Remove" class="w-7 h-7 rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-600"><i class="bx bx-trash"></i></button>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            @endforeach
            @if ($accounts->isEmpty())
                <p class="px-4 py-6 text-center text-xs text-gray-400">No number saved yet. They are saved by themselves when a transaction for this customer is done — or add them here.</p>
            @endif
            <p class="px-4 py-2 text-[11px] text-gray-400 border-t border-gray-50">A number saved here picks this customer by itself on the POS (only if no other customer has it).</p>
        </div>

        {{-- ── Khata / transactions ── --}}
        <div class="lg:col-span-2 bg-white rounded-2xl border border-gray-200 overflow-hidden">
            <div class="flex items-center gap-1 px-2 pt-2 border-b border-gray-100">
                @foreach (['khata' => ['Khata', 'bx-book'], 'transactions' => ['Transactions', 'bx-transfer']] as $key => [$label, $icon])
                    <button type="button" wire:click="$set('tab', '{{ $key }}')"
                        class="px-3 py-2 text-sm font-medium border-b-2 -mb-px {{ $tab === $key ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700' }}">
                        <i class="bx {{ $icon }}"></i> {{ $label }}
                    </button>
                @endforeach
            </div>

            @if ($tab === 'khata')
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-xs text-gray-500">
                            <tr>
                                <th class="px-3 py-2 text-left font-medium">When</th>
                                <th class="px-3 py-2 text-left font-medium">What</th>
                                <th class="px-3 py-2 text-right font-medium">Owes +</th>
                                <th class="px-3 py-2 text-right font-medium">Paid −</th>
                                <th class="px-3 py-2 text-right font-medium">Balance</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($entries as $e)
                                <tr wire:key="e-{{ $e->id }}">
                                    <td class="px-3 py-2 whitespace-nowrap text-xs text-gray-500">{{ local_time($e->created_at)?->format('d M, h:i A') }}</td>
                                    <td class="px-3 py-2">
                                        <p class="text-gray-800">{{ $e->typeLabel() }} @if ($e->method) <span class="text-xs text-gray-400">· {{ \App\Models\CustomerEntry::METHODS[$e->method] ?? $e->method }}</span> @endif</p>
                                        <p class="text-xs text-gray-400 truncate max-w-xs">{{ $e->note }}{{ $e->user ? ' · ' . $e->user->name : '' }}</p>
                                    </td>
                                    <td class="px-3 py-2 text-right whitespace-nowrap text-amber-600">{{ $e->amount > 0 ? $tk($e->amount) : '' }}</td>
                                    <td class="px-3 py-2 text-right whitespace-nowrap text-emerald-600">{{ $e->amount < 0 ? $tk(-$e->amount) : '' }}</td>
                                    <td class="px-3 py-2 text-right whitespace-nowrap font-medium {{ ($e->running ?? 0) > 0.005 ? 'text-amber-700' : (($e->running ?? 0) < -0.005 ? 'text-emerald-700' : 'text-gray-400') }}">
                                        {{ $tk(abs($e->running ?? 0)) }}<span class="text-[10px] text-gray-400 ml-0.5">{{ ($e->running ?? 0) > 0.005 ? 'baki' : (($e->running ?? 0) < -0.005 ? 'adv' : '') }}</span>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-3 py-10 text-center text-sm text-gray-400">Nothing yet. A <b>Due</b> on the POS for this customer comes here by itself.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($entries->hasPages()) <div class="px-4 py-3 border-t border-gray-100">{{ $entries->links() }}</div> @endif
            @else
                <div class="divide-y divide-gray-100">
                    @forelse ($transactions as $t)
                        @php $profit = $t->profit(); @endphp
                        <div wire:key="t-{{ $t->id }}" class="flex items-center gap-3 px-4 py-2.5">
                            <i class="bx {{ $t->direction === '+' ? 'bx-down-arrow-alt text-emerald-500' : 'bx-up-arrow-alt text-gray-400' }} text-xl"></i>
                            <div class="min-w-0 flex-1">
                                <p class="text-sm text-gray-800 truncate">{{ $t->title() }} <span class="font-mono text-gray-500">{{ $t->customer_number }}</span></p>
                                <p class="text-xs text-gray-400">{{ local_time($t->created_at)?->format('d M Y, h:i A') }} · {{ $t->reference }}</p>
                            </div>
                            <div class="text-right shrink-0">
                                <p class="text-sm font-semibold {{ $t->direction === '+' ? 'text-emerald-600' : 'text-gray-800' }}">{{ $tk($t->amount) }}</p>
                                <p class="text-[11px]">
                                    <span class="px-1.5 rounded {{ \App\Models\Transaction::statusColor($t->status) }}">{{ \App\Models\Transaction::statusLabel($t->status) }}</span>
                                    @if ($t->payment_status === 'due') <span class="px-1.5 rounded bg-red-100 text-red-600">due</span> @endif
                                    @if ($profit !== null) <span class="text-indigo-500">+{{ number_format($profit, 2) }}</span> @endif
                                </p>
                            </div>
                        </div>
                    @empty
                        <p class="px-4 py-10 text-center text-sm text-gray-400">No transaction yet.</p>
                    @endforelse
                </div>
                @if ($transactions->hasPages()) <div class="px-4 py-3 border-t border-gray-100">{{ $transactions->links() }}</div> @endif
            @endif
        </div>
    </div>

    {{-- ── Number form ── --}}
    <div x-cloak x-data="{ open: @entangle('accModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-md bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">{{ $accId ? 'Edit' : 'Add' }} number</h2>
                <p class="text-xs text-gray-500">Their own SIM, a family member's number they recharge, their bKash / Nagad, a meter they pay.</p>
            </div>
            <form wire:submit.prevent="saveAccount" class="px-6 pb-5 space-y-3">
                <div class="grid grid-cols-3 gap-2">
                    @foreach (\App\Models\CustomerAccount::KINDS as $k => $l)
                        <label class="cursor-pointer">
                            <input wire:model.live="accKind" type="radio" value="{{ $k }}" class="peer sr-only">
                            <span class="flex flex-col items-center gap-0.5 rounded-lg border border-gray-300 px-2 py-2 text-xs peer-checked:border-indigo-500 peer-checked:bg-indigo-50 peer-checked:text-indigo-700">
                                <i class="bx {{ $kindIcons[$k] }} text-lg"></i> {{ $l }}
                            </span>
                        </label>
                    @endforeach
                </div>
                @if ($accKind === 'wallet')
                    <div>
                        <select wire:model="accServiceId" class="{{ $input }}">
                            <option value="">Wallet…</option>
                            @foreach ($wallets as $w) <option value="{{ $w->id }}">{{ $w->name }}</option> @endforeach
                        </select>
                        @error('accServiceId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                @endif
                @if ($accKind === 'bill')
                    <div>
                        <select wire:model="accProductId" class="{{ $input }}">
                            <option value="">Bill / meter…</option>
                            @foreach ($bills as $b) <option value="{{ $b->id }}">{{ $b->name }}</option> @endforeach
                        </select>
                        @error('accProductId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div class="grid grid-cols-3 gap-2">
                    <div class="col-span-2">
                        <input wire:model="accNumber" type="tel" inputmode="numeric" placeholder="{{ $accKind === 'bill' ? 'Meter / account no.' : '01XXXXXXXXX' }}" autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $input }} font-mono">
                    </div>
                    <select wire:model="accType" class="{{ $input }}">
                        <option value="">Type</option>
                        @foreach ($typeOptions as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                    </select>
                    @error('accNumber') <p class="col-span-3 text-xs text-red-500">{{ $message }}</p> @enderror
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <select wire:model="accRelation" class="{{ $input }}">
                        @foreach (\App\Models\CustomerAccount::RELATIONS as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                    </select>
                    <input wire:model="accHolder" type="text" placeholder="Whose? (name)" autocomplete="off" class="{{ $input }}">
                </div>
                <input wire:model="accLabel" type="text" placeholder="Note (e.g. village home meter)" autocomplete="off" class="{{ $input }}">
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Take payment ── --}}
    <div x-cloak x-data="{ open: @entangle('payModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">Take payment</h2>
                <p class="text-xs text-gray-500">Pays their oldest dues first. Left over stays as part payment / advance.</p>
            </div>
            <form wire:submit.prevent="savePay" class="px-6 pb-5 space-y-3">
                <input wire:model="payAmount" type="text" inputmode="decimal" placeholder="Amount" autocomplete="off" class="{{ $input }} text-center text-xl font-semibold">
                <select wire:model="payMethod" class="{{ $input }}">
                    @foreach (\App\Models\CustomerEntry::METHODS as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                </select>
                @if ($cashShop)
                    <p class="-mt-1 text-xs text-gray-400">Cash goes into the drawer of <span class="font-medium text-gray-600">{{ $cashShop }}</span></p>
                @endif
                <input wire:model="payNote" type="text" placeholder="Note (optional)" autocomplete="off" class="{{ $input }}">
                <div>
                    <input wire:model="payPin" type="password" inputmode="numeric" placeholder="{{ $hasPin ? 'Action PIN' : 'Set an action PIN on the POS first' }}" autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $input }} text-center tracking-widest">
                    @error('payPin') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700">Save payment</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Khata entry ── --}}
    <div x-cloak x-data="{ open: @entangle('entryModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">Khata entry</h2>
            </div>
            <form wire:submit.prevent="saveEntry" class="px-6 pb-5 space-y-3">
                <div class="grid grid-cols-3 gap-2">
                    @foreach (['deposit' => ['Jama', 'They left money with us'], 'given' => ['Given', 'We gave them money (loan)'], 'adjust' => ['Adjust', '+ owes more · − owes less']] as $v => [$l, $hint])
                        <label class="cursor-pointer" title="{{ $hint }}">
                            <input wire:model.live="entryType" type="radio" value="{{ $v }}" class="peer sr-only">
                            <span class="block text-center rounded-lg border border-gray-300 px-2 py-2 text-xs peer-checked:border-indigo-500 peer-checked:bg-indigo-50 peer-checked:text-indigo-700">{{ $l }}</span>
                        </label>
                    @endforeach
                </div>
                <p class="-mt-1 text-xs text-gray-500">
                    @if ($entryType === 'deposit') They leave money with us — it is used for their next dues. @elseif ($entryType === 'given') We gave them money — they owe it. @else Fix the balance: <b>+</b> they owe more, <b>−</b> they owe less. Say why. @endif
                </p>
                <input wire:model="entryAmount" type="text" inputmode="decimal" placeholder="{{ $entryType === 'adjust' ? '+50 or -50' : 'Amount' }}" autocomplete="off" class="{{ $input }} text-center text-lg font-semibold">
                @if ($entryType !== 'adjust')
                    <select wire:model="entryMethod" class="{{ $input }}">
                        @foreach (\App\Models\CustomerEntry::METHODS as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                    </select>
                @endif
                <input wire:model="entryNote" type="text" placeholder="{{ $entryType === 'adjust' ? 'Why? (required)' : 'Note (optional)' }}" autocomplete="off" class="{{ $input }}">
                <div>
                    <input wire:model="entryPin" type="password" inputmode="numeric" placeholder="Action PIN" autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $input }} text-center tracking-widest">
                    @error('entryPin') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>
