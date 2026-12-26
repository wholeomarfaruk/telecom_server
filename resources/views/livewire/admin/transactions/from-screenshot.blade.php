{{-- "Add from screenshot": a wallet app transaction (no SMS). The picture is read in the browser (Tesseract.js). --}}
@php $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500'; @endphp
<div>
    <div x-cloak x-data="{
            open: @entangle('open'),
            busy: false, progress: 0, error: '', preview: null,
            {{-- file: a chosen File, or the URL of a receipt shared from the phone; extra: text shared with it --}}
            async readFile(file, extra = '', phoneText = '') {
                if (! file) return;
                this.preview = typeof file === 'string' ? file : URL.createObjectURL(file);
                this.error = ''; this.busy = true; this.progress = 0;
                try {
                    if (! window.Tesseract) {
                        await new Promise((ok, bad) => {
                            const s = document.createElement('script');
                            s.src = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
                            s.onload = ok; s.onerror = bad; document.head.appendChild(s);
                        });
                    }
                    const log = pass => m => { if (m.status === 'recognizing text') this.progress = Math.round((pass + m.progress) * 50); };
                    {{-- Two reads: Bangla + English for the labels and money ('eng' alone reads ৳ as 5),
                         English alone for the TrxID ('eng+ben' turns DLN28QORS4 into digits). --}}
                    const both = await window.Tesseract.recognize(file, 'eng+ben', { logger: log(0) });
                    let latin = phoneText || '';
                    if (! latin) {
                        try { latin = (await window.Tesseract.recognize(file, 'eng', { logger: log(1) })).data.text; } catch (e) {}
                    }
                    this.$wire.set('latin', latin, false);
                    this.$wire.set('text', both.data.text + (extra ? '\n\n' + extra : ''), false);
                    await this.$wire.readText();
                } catch (e) {
                    this.error = 'ছবিটা পড়া গেল না — নিচে নিজে লিখে দিন।';
                } finally {
                    this.busy = false;
                }
            }
        }" x-on:screenshot-proof.window="readFile($event.detail.url, $event.detail.extra, $event.detail.latin)" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-lg max-h-[94vh] overflow-y-auto bg-white rounded-2xl shadow-2xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">Add from a wallet app screenshot</h2>
                <p class="text-xs text-gray-500 mt-0.5" lang="bn">অ্যাপে করা লেনদেনের SMS আসে না। স্ক্রিনশট দিন — লেখা পড়ে ফর্ম ভরে যাবে। সেভ করার আগে সব মিলিয়ে নিন।</p>
                @if ($check && ! \App\Services\Shops\Shops::hides('gaps'))
                    <p class="mt-2 text-xs rounded-lg bg-amber-50 border border-amber-200 text-amber-800 px-3 py-2" lang="bn">
                        ব্যালেন্সে ৳{{ number_format(abs((float) $check->gap), 2) }} {{ (float) $check->gap < 0 ? 'কম' : 'বেশি' }} — SMS ছাড়া {{ (float) $check->gap < 0 ? 'বের হয়েছে' : 'এসেছে' }}{{ (float) $check->covered > 0 ? '; ৳' . number_format((float) $check->covered, 2) . ' পাওয়া গেছে, ৳' . number_format(\App\Services\Transactions\BalanceChecks::remaining($check), 2) . ' বাকি' : '' }}। এটার স্ক্রিনশট দিন (একাধিক লেনদেন হলে একটা একটা করে)।
                    </p>
                @endif
            </div>
            <form wire:submit.prevent="save" class="px-6 pb-5 space-y-3">
                <label class="flex items-center gap-3 rounded-xl border-2 border-dashed border-gray-300 px-4 py-3 cursor-pointer hover:border-indigo-400 hover:bg-indigo-50/40">
                    <template x-if="preview"><img :src="preview" alt="" class="w-14 h-20 object-cover rounded-md border border-gray-200"></template>
                    <template x-if="! preview"><i class="bx bx-image-add text-3xl text-indigo-500"></i></template>
                    <span class="text-sm text-gray-700">
                        <span class="font-medium">Choose the screenshot</span>
                        <span class="block text-xs text-gray-400" x-show="! busy">bKash / Nagad / Rocket / Upay receipt — send money, cash in/out, recharge, meter, bill, fee, payment · read on this computer, free</span>
                        <span class="block text-xs text-indigo-600" x-show="busy"><i class="bx bx-loader-alt bx-spin"></i> Reading… <span x-text="progress + '%'"></span></span>
                        <span class="block text-xs text-red-500" x-show="error" x-text="error" lang="bn"></span>
                    </span>
                    <input type="file" accept="image/*" wire:model="shot" x-on:change="readFile($event.target.files[0])" class="sr-only">
                </label>
                @error('shot') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                @if ($proofId)
                    <p class="text-xs text-indigo-700"><i class="bx bx-share-alt"></i> Shared from the phone — kept as the entry's proof.</p>
                @endif
                {{-- Cross-match: the receipt's balance · the wallet's real balance (the phone checks it on a share) · ours --}}
                @if (($readBalance !== null || $readAt || $proofCheck) && ! \App\Services\Shops\Shops::hides('balance'))
                    @php
                        $wallet = $balanceAccount && in_array($balanceAccount->balance_source, \App\Models\AgentSimService::WALLET_SOURCES, true) ? $balanceAccount : null;
                        $checking = $proofCheck && $proofCheck->status === \App\Models\BalanceCheck::PENDING;
                    @endphp
                    <div class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-700 space-y-0.5" lang="bn" @if ($checking) wire:poll.3s="refreshCheck" @endif>
                        @if ($readAt)
                            <p>রসিদের সময় {{ \Illuminate\Support\Carbon::parse($readAt)->format('d M, h:i A') }}</p>
                        @endif
                        @if ($readBalance !== null)
                            <p>রসিদে নতুন ব্যালেন্স <b>৳{{ number_format((float) $readBalance, 2) }}</b></p>
                        @endif
                        @if ($checking)
                            <p class="text-sky-700"><i class="bx bx-loader-alt bx-spin"></i> ফোন ওয়ালেটের আসল ব্যালেন্স চেক করছে…</p>
                        @elseif ($proofCheck && $proofCheck->real_balance === null && $proofCheck->status !== \App\Models\BalanceCheck::PENDING)
                            <p class="text-amber-700">ব্যালেন্স চেক হয়নি — *247# এ নিজে দেখে নিন।</p>
                        @endif
                        @if ($wallet)
                            <p>ওয়ালেটের ব্যালেন্স <b>৳{{ number_format((float) $wallet->balance, 2) }}</b> <span class="text-gray-400">({{ local_time($wallet->balance_updated_at)?->format('h:i A') }}, {{ $wallet->balance_source === 'ussd' ? 'USSD চেক' : 'SMS' }})</span></p>
                            @if ($readBalance !== null)
                                @if (abs((float) str_replace(',', '', $readBalance) - (float) $wallet->balance) < 0.01)
                                    <p class="text-emerald-700 font-medium"><i class="bx bx-check-circle"></i> রসিদের ব্যালেন্স আর ওয়ালেটের ব্যালেন্স মিলেছে — এটাই শেষ লেনদেন।</p>
                                @else
                                    <p class="text-amber-700">মেলেনি: রসিদ ৳{{ $readBalance }}, ওয়ালেট এখন ৳{{ number_format((float) $wallet->balance, 2) }} — রসিদের পরে আরও লেনদেন হয়েছে, নাহলে পুরনো রসিদ।</p>
                                @endif
                            @endif
                        @elseif ($balanceAccount && $balanceAccount->balance !== null)
                            <p>আমাদের হিসাবে ব্যালেন্স ৳{{ number_format((float) $balanceAccount->balance, 2) }}</p>
                        @endif
                    </div>
                @endif
                <label class="flex items-start gap-2 text-xs text-gray-700 cursor-pointer" lang="bn">
                    <input type="checkbox" wire:model="counted" class="mt-0.5 rounded border-gray-300 text-indigo-600">
                    <span>ওয়ালেটের ব্যালেন্সে আগেই ধরা আছে — সেভ করলে আমাদের ব্যালেন্স বদলাবে না
                        <span class="block text-gray-400">(ব্যালেন্স চেক / SMS এই লেনদেনের পরে এসেছে। না হলে টিক তুলে দিন।)</span></span>
                </label>

                <details class="text-xs" @if (trim($text) !== '') open @endif>
                    <summary class="cursor-pointer text-indigo-600 select-none">Text read from the picture (fix it, or paste an SMS / notification)</summary>
                    <textarea wire:model="text" rows="4" class="{{ $input }} mt-1 font-mono text-xs"></textarea>
                    <button type="button" wire:click="readText" class="mt-1 px-3 py-1.5 text-xs font-medium text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg hover:bg-indigo-100">Fill the form from this text</button>
                </details>

                <select wire:model.live="accountId" class="{{ $input }}">
                    @foreach ($accounts as $acc)
                        <option value="{{ $acc->id }}">{{ $acc->service?->name }} · {{ \App\Services\Transactions\TransactionService::accountLabel($acc) }}{{ $acc->account_kind ? ' · ' . (\App\Models\AgentSimService::KINDS[$acc->account_kind] ?? '') : '' }}</option>
                    @endforeach
                </select>

                <div class="grid grid-cols-2 gap-2">
                    <label class="cursor-pointer">
                        <input wire:model.live="direction" type="radio" value="-" class="peer sr-only">
                        <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-indigo-500 peer-checked:bg-indigo-50 peer-checked:text-indigo-700"><i class="bx bx-up-arrow-alt"></i> Money went out</span>
                    </label>
                    <label class="cursor-pointer">
                        <input wire:model.live="direction" type="radio" value="+" class="peer sr-only">
                        <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-emerald-500 peer-checked:bg-emerald-50 peer-checked:text-emerald-700"><i class="bx bx-down-arrow-alt"></i> Money came in</span>
                    </label>
                </div>

                @if ($direction === '-')
                    <select wire:model="actionId" class="{{ $input }}">
                        <option value="">What was done? (send money, cash in, recharge, meter, bill, fee, payment …)</option>
                        @foreach ($actions as $a)
                            <option value="{{ $a->id }}">{{ $a->product?->name ?? $a->name }} · {{ $a->name }}</option>
                        @endforeach
                    </select>
                @endif

                <div class="grid grid-cols-2 gap-2">
                    <input wire:model="amount" type="text" inputmode="decimal" placeholder="Amount (৳)" autocomplete="off" class="{{ $input }} text-lg font-bold text-center col-span-2">
                    <input wire:model="number" type="tel" inputmode="numeric" placeholder="{{ $direction === '-' ? 'To number' : 'From number (optional)' }}" autocomplete="off" class="{{ $input }} font-mono">
                    <input wire:model="trx" type="text" placeholder="TrxID" autocomplete="off" class="{{ $input }} font-mono uppercase">
                    @error('trx') <p class="col-span-2 text-xs text-red-600 font-medium">{{ $message }}</p> @enderror
                    @if ($direction === '-')
                        <input wire:model="fee" type="text" inputmode="decimal" placeholder="Fee / charge (৳)" autocomplete="off" class="{{ $input }}">
                        <select wire:model.live="payment" class="{{ $input }}">
                            <option value="paid">Customer paid</option>
                            <option value="due">Customer owes (due)</option>
                            <option value="transfer">Own transfer — not a sale</option>
                        </select>
                        @if ($payment !== 'transfer')
                            <input wire:model="charged" type="text" inputmode="decimal" placeholder="Customer paid / owes (৳) — blank = usual price" autocomplete="off" class="{{ $input }} col-span-2">
                        @endif
                    @endif
                </div>
                <input wire:model="note" type="text" placeholder="Note (optional)" class="{{ $input }}">
                @if ($shops->isNotEmpty())
                    {{-- Looking at all shops: whose entry is it --}}
                    <select wire:model="shopId" class="{{ $input }}">
                        <option value="">Which shop? (you are looking at all shops)</option>
                        @foreach ($shops as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach
                    </select>
                @endif
                <input wire:model="pin" type="text" inputmode="numeric" autocomplete="off" data-lpignore="true" data-1p-ignore maxlength="6" placeholder="Action PIN" style="-webkit-text-security: disc"
                    class="{{ $input }} text-center font-mono text-lg tracking-[0.5em]">
                @error('pin') <p class="text-xs text-red-500 text-center">{{ $message }}</p> @enderror
                @error('amount') <p class="text-xs text-red-500 text-center">{{ $message }}</p> @enderror
                <div class="grid grid-cols-2 gap-2 pt-1">
                    <button @click="open = false" type="button" class="px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="save,shot" class="px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-60">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>
