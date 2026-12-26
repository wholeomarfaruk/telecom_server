{{-- Transaction details drawer. Needs $detail, closeDetail(); actions need openAction() ($withActions). --}}
@php $tk = fn ($v) => '৳' . number_format((float) $v, 2); @endphp
    @if ($detail)
        @php $hidden = $detail->hidesNumber(); $shopOnly = \App\Services\Shops\Shops::walletProfitHidden();
            $hides = array_map(fn ($k) => \App\Services\Shops\Shops::hides($k), ['sms' => 'sms', 'sim' => 'sim', 'ussd' => 'ussd', 'receipts' => 'receipts', 'profit' => 'profit']); @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-black/40" wire:click.self="closeDetail">
            <div class="w-full max-w-md h-full bg-white shadow-2xl overflow-y-auto">
                <div class="flex items-center justify-between px-5 py-4 border-b border-gray-100 sticky top-0 bg-white">
                    <div>
                        <p class="text-xs text-gray-400 font-mono">{{ $detail->reference }}</p>
                        <h2 class="text-base font-semibold text-gray-900">{{ $detail->title() }}</h2>
                    </div>
                    <button type="button" wire:click="closeDetail" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
                </div>
                {{-- Still moving: keep the status fresh (POS stops its own refresh while this is open); $live false: a form is open over it --}}
                @if (($live ?? true) && in_array($detail->status, \App\Models\Transaction::ACTIVE, true)) <span wire:poll.3s wire:key="detail-live-{{ $detail->id }}"></span> @endif
                <div class="p-5 space-y-4">
                    <div class="text-center">
                        <p class="text-3xl font-bold {{ $detail->direction === '+' ? 'text-emerald-600' : 'text-gray-900' }}">{{ $detail->direction }}{{ $tk($detail->amount) }}</p>
                        <div class="flex justify-center gap-1.5 mt-2">
                            <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::statusColor($detail->status) }}">{{ \App\Models\Transaction::statusLabel($detail->status) }}</span>
                            @if ($detail->payment_status)
                                <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::paymentColor($detail->payment_status) }}">{{ \App\Models\Transaction::paymentLabel($detail->payment_status) }}</span>
                            @endif
                        </div>
                        @if ($detail->status_reason) <p class="text-xs text-orange-600 mt-2">{{ $detail->shownText($detail->status_reason) }}</p> @endif
                        @include('livewire.admin.transactions.partials.guide-box', ['guide' => $detail->guide(), 'class' => 'mt-3'])
                        @if ($detail->flag_reason)
                            <p class="text-xs mt-2 {{ $detail->needsCheck() ? 'text-red-600 font-semibold' : 'text-gray-500' }}">
                                <i class="bx bx-error"></i> {{ $detail->shownText($detail->flag_reason) }}
                                @if ($detail->verified_at) · checked genuine by {{ $detail->verifier?->name }}, {{ local_time($detail->verified_at)?->format('d M, h:i A') }} @endif
                            </p>
                        @endif
                    </div>
                    <dl class="grid grid-cols-3 gap-y-2 text-sm">
                        @foreach ([
                            [$detail->direction === '+' ? 'From' : 'To', $detail->shownNumber()],
                            [$detail->product?->contactLabel() ?? 'Contact', $detail->contact_number],
                            ['Type', $detail->action ? $detail->action->code . ' · ' . $detail->action->name : ($detail->kind === 'cash_out_received' && $detail->smsRule ? $detail->smsRule->code . ' · ' . $detail->smsRule->name : null)],
                            ['SMS rule', $detail->kind !== 'cash_out_received' && $detail->smsRule ? $detail->smsRule->code : null],
                            ['Operator', $detail->operator ? strtoupper($detail->operator) : null],
                            ['Account type', $detail->account_type],
                            ['Customer', ! $hidden && ($detail->profile ? $detail->profile->display_name . ($detail->profile->phone ? ' · ' . $detail->profile->phone : '') : $detail->customer_name) ? ($detail->profile ? $detail->profile->display_name . ($detail->profile->phone ? ' · ' . $detail->profile->phone : '') : $detail->customer_name) . ($detail->face_score !== null ? ' · known by face (' . number_format((float) $detail->face_score * 100) . '%)' : '') : null],
                            ['TrxID', $detail->trx_id],
                            ['Our number', $hides['sim'] ? null : $detail->account_number],
                            ['Phone', $hides['sim'] ? null : $detail->simLabel(' · ')],
                            ['Balance before', ! $shopOnly && $detail->balance_before !== null ? $tk($detail->balance_before) : null],
                            ['Balance after', ! $shopOnly && $detail->balance_after !== null ? $tk($detail->balance_after) : null],
                            [$detail->direction === '+' ? 'Cash given' : 'Customer paid', $detail->charged !== null ? $tk($detail->charged) : null],
                            [$detail->direction === '+' ? 'We kept' : 'Service charge', $detail->serviceCharge() !== null ? ($detail->serviceCharge() < 0 ? '−' . $tk(abs($detail->serviceCharge())) : $tk($detail->serviceCharge())) : null],
                            ['Fee (wallet took)', $detail->fee !== null ? ((float) $detail->fee == 0 ? 'Free' : '−' . $tk($detail->fee)) . ($detail->fee_manual ? ' · set by hand' : '') : null],
                            ['Commission', $shopOnly ? null : ($detail->commission !== null ? ($detail->commission < 0 ? 'Fee ' . $tk(abs((float) $detail->commission)) : $tk($detail->commission)) : ($detail->balance_after !== null ? 'Unknown (balance moved by something else)' : null))],
                            [$shopOnly ? 'Your profit' : 'Profit', ! $hides['profit'] && $detail->shownProfit() !== null ? $tk($detail->shownProfit()) : null],
                            [$shopOnly ? 'Your commission' : 'Shop commission', ! $hides['profit'] && ($shopCommission = (float) \App\Models\CommissionEntry::where('transaction_id', $detail->id)->where('type', 'earn')->sum('amount')) ? $tk($shopCommission) : null],
                            ['Created by', ($detail->creator?->name ?? $detail->channel) . ($detail->manual ? ' · by hand (no SMS / app)' : '')],
                            ['Sent by', $detail->sender?->name],
                            ['Note', $detail->shownText($detail->note)],
                            ['Offer', $detail->offer['text'] ?? null],
                            ['Wallet reference', $detail->send_reference],
                        ] as [$label, $value])
                            @if ($value !== null && $value !== '')
                                <dt class="text-gray-400">{{ $label }}</dt>
                                <dd class="col-span-2 text-gray-800 break-words {{ in_array($label, ['To', 'From', 'TrxID', 'Our number'], true) ? 'font-mono' : '' }}">{{ $value }}</dd>
                            @endif
                        @endforeach
                    </dl>
                    @if ($detail->response && ! $hides['ussd'])
                        <div><p class="text-xs font-semibold text-gray-500 mb-1">Phone (USSD) answer</p><p class="text-sm text-gray-700 bg-gray-50 rounded-lg p-3 whitespace-pre-line">{{ $detail->shownText($detail->response) }}</p></div>
                    @endif
                    @if ($detail->proof_path && ! $hidden && ! $hides['receipts'])
                        <a href="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($detail->proof_path) }}" target="_blank" rel="noopener" class="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">
                            <i class="bx bx-image text-indigo-500"></i> Wallet app screenshot <i class="bx bx-link-external ml-auto text-gray-400"></i>
                        </a>
                    @endif
                    @if ($detail->sms_body && ! $hides['sms'])
                        <div><p class="text-xs font-semibold text-gray-500 mb-1">SMS</p><p class="text-sm text-gray-700 bg-emerald-50/60 rounded-lg p-3 whitespace-pre-line">{{ $detail->shownText($detail->sms_body) }}</p></div>
                    @endif
                    <div>
                        <p class="text-xs font-semibold text-gray-500 mb-2">History <span class="font-normal text-gray-400">· everything that happened, oldest first</span></p>
                        <ol class="relative border-l border-gray-200 ml-1.5 space-y-3">
                            @foreach ($detail->events as $event)
                                @php
                                    $d = $event->data ?? [];
                                    $said = array_diff_key(array_filter([
                                        'USSD screens' => ! empty($d['screens']) ? implode("\n────────\n", (array) $d['screens']) : null,
                                        'Phone (USSD) answer' => empty($d['screens']) ? ($d['response'] ?? null) : null,
                                        'Phone said' => $d['reason'] ?? null,
                                        'SMS' => $hides['sms'] ? null : ($d['sms'] ?? null),
                                        'Option to press' => $d['option'] ?? null,
                                        'Answer before sending again' => $d['previous_response'] ?? null,
                                        'Reason before sending again' => $d['previous_reason'] ?? null,
                                    ]), $hides['ussd'] ? array_flip(['USSD screens', 'Phone (USSD) answer', 'Phone said', 'Answer before sending again']) : []);
                                @endphp
                                <li wire:key="event-{{ $event->id }}" class="ml-4">
                                    <span class="absolute -left-1.5 mt-1.5 w-3 h-3 rounded-full border-2 border-white {{ str_contains(\App\Models\Transaction::statusColor($event->to_status), 'emerald') ? 'bg-emerald-500' : (str_contains(\App\Models\Transaction::statusColor($event->to_status), 'red') ? 'bg-red-500' : 'bg-indigo-400') }}"></span>
                                    <p class="text-sm text-gray-800"><b>{{ \App\Models\Transaction::statusLabel($event->to_status) }}</b> · {{ $detail->shownText($event->note) }}</p>
                                    <p class="text-xs text-gray-400">{{ local_time($event->created_at)?->format('d M, h:i:s A') }}{{ $event->user ? ' · ' . $event->user->name : '' }}{{ ! empty($d['phone']) && ! $hides['sim'] ? ' · ' . $d['phone'] . ' SIM ' . ($d['slot'] ?? '?') : '' }}</p>
                                    @if (! empty($d['bn']['what']))
                                        <p class="mt-1 text-xs text-gray-700 leading-snug" lang="bn"><b>{{ $d['bn']['what'] }}</b> {{ $d['bn']['todo'] ?? '' }}</p>
                                    @endif
                                    @foreach ($said as $label => $text)
                                        <details wire:ignore.self class="mt-1 group">
                                            <summary class="text-xs text-indigo-600 cursor-pointer select-none">{{ $label }}</summary>
                                            <p class="mt-1 text-xs text-gray-700 bg-gray-50 rounded p-2 whitespace-pre-line break-words">{{ $detail->shownText($text) }}</p>
                                        </details>
                                    @endforeach
                                </li>
                            @endforeach
                        </ol>
                    </div>
                    @if (($withActions ?? false) && ! $hidden && $detail->customer_number && strlen(\App\Models\CustomerAccount::digits($detail->customer_number)) >= 4)
                        @canany(['transaction.manage', 'profile.edit'])
                            @if ($detail->profile && ! ($detailSaved ?? true))
                                <button type="button" wire:click="saveNumberToCustomer({{ $detail->id }})" class="w-full flex items-center gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-indigo-100">
                                    <i class="bx bx-bookmark-plus"></i> Save {{ $detail->customer_number }} to {{ $detail->profile->display_name }}
                                </button>
                            @endif
                            @if (method_exists($this, 'openSaveNumber'))
                                <button type="button" wire:click="openSaveNumber({{ $detail->id }})" class="w-full flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">
                                    <i class="bx bx-user-plus text-indigo-500"></i>
                                    {{ $detail->profile ? 'Save ' . $detail->customer_number . ' to a customer (whose number, nickname)' : 'No customer yet: save ' . $detail->customer_number . ' to a customer (pick or add)' }}
                                </button>
                            @endif
                        @endcanany
                    @endif
                    @if ($detail->profile && ! $hidden)
                        <a href="{{ route('admin.customers.show', $detail->profile) }}" wire:navigate class="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">
                            <i class="bx bx-book text-indigo-500"></i> {{ $detail->profile->display_name }}'s khata & numbers <i class="bx bx-chevron-right ml-auto text-gray-400"></i>
                        </a>
                    @endif
                    @if ($withActions ?? false)
                    @can('transaction.manage')
                        <div class="flex flex-wrap gap-2 pt-2 border-t border-gray-100">
                            @if (\App\Services\Transactions\TransactionService::editable($detail) && method_exists($this, 'openEdit'))
                                <button type="button" wire:click="openEdit({{ $detail->id }})" class="inline-flex items-center gap-1 px-3 py-2 text-sm font-medium text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg hover:bg-indigo-100"><i class="bx bx-edit-alt"></i> Edit</button>
                            @endif
                            @if ($detail->status !== 'cancelled' && method_exists($this, 'openEdit'))
                                <button type="button" wire:click="openAction({{ $detail->id }}, 'fee')" class="px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50" title="Free offer, or the wallet took a different fee">Set fee</button>
                            @endif
                            @if ($detail->status === 'requested' || ($detail->status === 'pending' && ! $detail->job_msg_id) || $detail->status === 'failed')
                                <button type="button" wire:click="openAction({{ $detail->id }}, 'done')" class="px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50" title="Staff did it on the wallet app">Done on the app</button>
                            @endif
                            @if (in_array($detail->status, ['processing', 'waiting', 'review'], true))
                                <button type="button" wire:click="openAction({{ $detail->id }}, 'resolve')" class="px-3 py-2 text-sm font-medium text-white bg-orange-500 rounded-lg hover:bg-orange-600">Mark successful / failed</button>
                            @endif
                            @if (in_array($detail->status, ['review', 'failed'], true))
                                <button type="button" wire:click="openAction({{ $detail->id }}, 'retry')" class="px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50" title="Only if you checked the phone did NOT do it">Send again</button>
                            @endif
                        </div>
                    @endcan
                    @endif
                </div>
            </div>
        </div>
    @endif

