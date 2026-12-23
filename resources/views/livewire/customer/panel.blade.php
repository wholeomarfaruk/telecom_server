@php
    // Admin's list for this service; without one, recharge still asks prepaid / postpaid.
    $typeOptions = $chosen?->product?->customerTypeOptions() ?? [];
    $product = $chosen?->product;
    // Contact step only when the service asks for one (e.g. DPDC token SMS number).
    $steps = [1 => 'সার্ভিস', 2 => 'নাম্বার', 3 => 'টাকা'] + ($product?->asksContact() ? [4 => 'যোগাযোগ'] : []) + [5 => 'নিশ্চিত'];
    $big = 'w-full rounded-2xl border-2 border-gray-200 bg-gray-50 px-4 py-4 text-center text-3xl font-bold tracking-wider text-gray-900 focus:border-indigo-500 focus:bg-white focus:ring-0';
    $next = 'flex-1 py-4 rounded-2xl bg-indigo-600 text-white text-lg font-semibold hover:bg-indigo-700 active:scale-[.99] transition disabled:opacity-60';
    $prev = 'px-6 py-4 rounded-2xl border-2 border-gray-200 text-gray-600 text-lg font-medium hover:bg-gray-50';
@endphp
<div class="space-y-6" @if ($step === 1) wire:poll.5s @endif
    {{-- Shared tablet: a half-filled request clears itself after 90 s without a touch. --}}
    x-data="{ idle: null, touch() { clearTimeout(this.idle); if ($wire.step > 1) this.idle = setTimeout(() => $wire.clear(), 90000) } }"
    x-init="touch()" @input="touch()" @click="touch()" x-effect="$wire.step; touch()"
    @kiosk-logout.window="$wire.set('logoutModal', true)">

    @if ($faceOn)
        @assets
            <meta name="face-models" content="{{ asset('models/human') }}/">
            @vite('resources/js/face.js')
        @endassets
    @endif

    @if (session('sent'))
        <div x-data="{ show: true }" x-init="setTimeout(() => show = false, 10000)" x-show="show" x-transition
            class="rounded-2xl border border-emerald-200 bg-emerald-50 px-5 py-4 text-base text-emerald-700 flex items-center gap-3">
            <i class="bx bx-check-circle text-3xl"></i> {{ session('sent') }}
        </div>
    @endif

    <div class="bg-white rounded-3xl shadow-sm border border-gray-200 p-5 sm:p-6">
        {{-- The camera knows this customer: just their name, one line. --}}
        @if ($faceName)
            <p class="-mt-1 mb-3 flex items-center gap-2 text-base font-semibold text-indigo-700 truncate">
                <span aria-hidden="true">👋</span> <span class="truncate">{{ $faceName }}</span>
            </p>
        @endif

        {{-- Progress --}}
        <div class="flex items-center gap-2 mb-6">
            @foreach ($steps as $n => $label)
                <div class="flex-1">
                    <div class="h-1.5 rounded-full {{ $step >= $n ? 'bg-indigo-600' : 'bg-gray-200' }}"></div>
                    <p class="mt-1.5 text-xs font-medium {{ $step === $n ? 'text-indigo-600' : ($step > $n ? 'text-gray-500' : 'text-gray-400') }}">{{ $loop->iteration }}. {{ $label }}</p>
                </div>
            @endforeach
        </div>

        {{-- Chosen service + account type on one line (steps 2–5). The type is pre-selected; tap to change. --}}
        @if ($step > 1 && $chosen)
            <div class="flex items-center gap-3 mb-5 rounded-2xl bg-indigo-50/60 px-3 py-2">
                @if ($chosen->logoUrl())
                    <img src="{{ $chosen->logoUrl() }}" alt="" class="w-10 h-10 object-contain shrink-0">
                @else
                    <span class="w-10 h-10 rounded-xl bg-indigo-100 text-indigo-700 flex items-center justify-center text-lg font-bold shrink-0">{{ mb_substr($chosen->product->name, 0, 1) }}</span>
                @endif
                <span class="flex-1 min-w-0 text-lg font-semibold text-gray-900 truncate">{{ $chosen->product->name }}</span>
                @if (count($typeOptions) > 1)
                    <div class="inline-flex shrink-0 rounded-xl bg-white p-1 border border-indigo-100">
                        @foreach ($typeOptions as $value => $label)
                            <label class="cursor-pointer">
                                <input wire:model.live="accountType" type="radio" value="{{ $value }}" class="peer sr-only">
                                <span class="block rounded-lg px-3 py-1.5 text-sm font-medium text-gray-500 peer-checked:bg-indigo-600 peer-checked:text-white">{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                @elseif ($typeOptions)
                    <span class="shrink-0 rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white">{{ reset($typeOptions) }}</span>
                @endif
                <button type="button" wire:click="clear" title="বাতিল" class="w-9 h-9 shrink-0 rounded-xl text-gray-400 hover:bg-white hover:text-gray-600"><i class="bx bx-x text-2xl"></i></button>
            </div>
        @endif

        @if ($step === 1)
            <h2 class="text-2xl font-bold text-gray-900 mb-4">কোন সার্ভিস নিবেন?</h2>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                @forelse ($tiles as $tile)
                    <button type="button" wire:key="tile-{{ $tile->id }}" wire:click="choose({{ $tile->id }})"
                        class="flex flex-col items-center justify-center gap-2 rounded-2xl border-2 border-gray-200 p-4 min-h-[9rem] hover:border-indigo-500 hover:bg-indigo-50/50 active:scale-[.98] transition">
                        @if ($tile->logoUrl())
                            <img src="{{ $tile->logoUrl() }}" alt="" class="w-16 h-16 object-contain">
                        @else
                            <span class="w-16 h-16 rounded-2xl bg-indigo-100 text-indigo-700 flex items-center justify-center text-2xl font-bold">{{ mb_substr($tile->product->name, 0, 1) }}</span>
                        @endif
                        <span class="text-lg font-semibold text-gray-800 leading-tight text-center">{{ $tile->product->name }}</span>
                    </button>
                @empty
                    <p class="col-span-full text-center text-gray-400 py-8">এখন কোন সার্ভিস চালু নেই।</p>
                @endforelse
            </div>

        @elseif ($step === 2)
            <form wire:submit.prevent="toAmount" class="space-y-5" autocomplete="off"
                x-data="{ n: {{ strlen($number) }}, press(d) { const f = $refs.f; f.value = d === 'del' ? f.value.slice(0, -1) : (f.value + d).slice(0, {{ $product?->numberMaxLength() ?? 20 }}); f.dispatchEvent(new Event('input')) } }">
                <div>
                    <label class="block text-xl font-semibold text-gray-800 mb-2">{{ $product?->numberLabel() }} লিখুন</label>
                    <input x-ref="f" wire:model="number" @input="n = $el.value.length" type="tel" inputmode="none" maxlength="{{ $product?->numberMaxLength() ?? 20 }}" placeholder="{{ $product?->numberPlaceholder() }}" autofocus class="{{ $big }} font-mono @error('number') !border-red-400 @enderror">
                    @if ($product?->number_length)
                        <p class="text-sm mt-1.5 text-center" :class="n === {{ $product->number_length }} ? 'text-emerald-600 font-medium' : 'text-gray-400'">
                            <span x-text="n"></span> / {{ $product->number_length }} সংখ্যা
                        </p>
                    @endif
                </div>
                {{-- Their numbers (camera knows them): tap the number, or the number with its usual amount. One row, swipe for more. --}}
                @if ($quick)
                    <div class="flex gap-2 overflow-x-auto snap-x pb-1 -mx-1 px-1 [scrollbar-width:none]">
                        @foreach ($quick as $i => $q)
                            <div wire:key="qn-{{ $i }}-{{ $q['number'] }}" class="snap-start shrink-0 flex rounded-2xl border-2 border-indigo-100 bg-indigo-50/50 overflow-hidden">
                                <button type="button" wire:click="pickNumber({{ $i }})" class="px-3 py-2 text-left hover:bg-indigo-100 active:scale-[.98] transition">
                                    <span class="block text-base font-semibold font-mono text-indigo-800 leading-tight">{{ $q['shown'] }}</span>
                                    @if ($q['label']) <span class="block text-xs text-gray-500 leading-tight truncate max-w-[8rem]">{{ $q['label'] }}</span> @endif
                                </button>
                                @if ($q['amount'])
                                    <button type="button" wire:click="pickNumber({{ $i }}, true)" class="px-3 py-2 border-l-2 border-indigo-100 bg-white text-base font-bold text-emerald-700 hover:bg-emerald-50 active:scale-[.98] transition">
                                        ৳{{ \App\Models\Product::amountText($q['amount']) }}
                                    </button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
                @include('livewire.customer.partials.keypad')
                <div class="flex gap-3">
                    <button type="button" wire:click="back" class="{{ $prev }}"><i class="bx bx-chevron-left"></i> পিছনে</button>
                    <button type="submit" class="{{ $next }}">পরবর্তী <i class="bx bx-chevron-right"></i></button>
                </div>
            </form>

        @elseif ($step === 4)
            <form wire:submit.prevent="afterContact" class="space-y-5" autocomplete="off"
                x-data="{ n: {{ strlen($contactNumber) }}, press(d) { const f = $refs.f; f.value = d === 'del' ? f.value.slice(0, -1) : (f.value + d).slice(0, {{ $product?->contactDigits() ?? 11 }}); f.dispatchEvent(new Event('input')) } }">
                <div>
                    <label class="block text-xl font-semibold text-gray-800 mb-2">
                        {{ $product?->contactLabel() }}
                        @unless ($product?->contactRequired()) <span class="text-base font-normal text-gray-400">(ঐচ্ছিক)</span> @endunless
                    </label>
                    <input x-ref="f" wire:model="contactNumber" @input="n = $el.value.length" type="tel" inputmode="none" maxlength="{{ $product?->contactDigits() ?? 11 }}" placeholder="{{ $product?->contactPlaceholder() }}" autofocus class="{{ $big }} font-mono @error('contactNumber') !border-red-400 @enderror">
                    <p class="text-sm mt-1.5 text-center" :class="n === {{ $product?->contactDigits() ?? 11 }} ? 'text-emerald-600 font-medium' : 'text-gray-400'">
                        <span x-text="n"></span> / {{ $product?->contactDigits() ?? 11 }} সংখ্যা
                        @unless ($product?->contactRequired()) · না থাকলে খালি রেখে পরবর্তী চাপুন @endunless
                    </p>
                </div>
                @include('livewire.customer.partials.keypad')
                <div class="flex gap-3">
                    <button type="button" wire:click="back" class="{{ $prev }}"><i class="bx bx-chevron-left"></i> পিছনে</button>
                    <button type="submit" class="{{ $next }}">পরবর্তী <i class="bx bx-chevron-right"></i></button>
                </div>
            </form>

        @elseif ($step === 3)
            <form wire:submit.prevent="toConfirm" class="space-y-5" autocomplete="off"
                x-data="{ press(d) { const f = $refs.f; f.value = d === 'del' ? f.value.slice(0, -1) : (f.value + d).slice(0, 7); f.dispatchEvent(new Event('input')) } }">
                <div>
                    <label class="block text-xl font-semibold text-gray-800 mb-2">কত টাকা?</label>
                    <div class="relative">
                        <span class="absolute left-5 top-1/2 -translate-y-1/2 text-3xl font-bold text-gray-400">৳</span>
                        <input x-ref="f" wire:model="amount" type="text" inputmode="none" placeholder="0" autofocus class="{{ $big }} @error('amount') !border-red-400 @enderror">
                    </div>
                </div>
                {{-- Suggested amounts / offers (Services → edit): one row, swipe for more. --}}
                @if ($quicks = $product?->quickAmounts())
                    <div class="flex gap-2 overflow-x-auto snap-x pb-1 -mx-1 px-1 [scrollbar-width:none]">
                        @foreach ($quicks as $q)
                            @php $v = \App\Models\Product::amountText($q['amount']); @endphp
                            <button type="button" @click="$refs.f.value = '{{ $v }}'; $refs.f.dispatchEvent(new Event('input'))"
                                class="snap-start shrink-0 {{ $q['label'] ? 'min-w-[7.5rem] text-left px-3 py-2' : 'min-w-[5.5rem] px-4 py-3' }} rounded-2xl border-2 border-indigo-100 bg-indigo-50/50 hover:border-indigo-400 active:scale-[.98] transition">
                                <span class="block text-lg font-semibold text-indigo-700 leading-tight">৳{{ $v }}</span>
                                @if ($q['label']) <span class="block text-xs text-gray-500 leading-tight truncate max-w-[9rem]">{{ $q['label'] }}</span> @endif
                            </button>
                        @endforeach
                    </div>
                @endif
                @include('livewire.customer.partials.keypad')
                <div class="flex gap-3">
                    <button type="button" wire:click="back" class="{{ $prev }}"><i class="bx bx-chevron-left"></i> পিছনে</button>
                    <button type="submit" class="{{ $next }}">পরবর্তী <i class="bx bx-chevron-right"></i></button>
                </div>
            </form>

        @else
            <form wire:submit.prevent="submit" class="space-y-5" autocomplete="off">
                {{-- Big and clear: the customer checks the number and the amount before sending. --}}
                @php
                    // 01684285963 → 01684 285963 (easier to read back)
                    $shown = strlen($number) === 11 ? substr($number, 0, 5) . ' ' . substr($number, 5) : trim(chunk_split($number, 4, ' '));
                @endphp
                <div class="rounded-3xl bg-gradient-to-b from-indigo-50 to-white border-2 border-indigo-100 px-4 py-6 text-center">
                    <p class="text-sm font-medium text-gray-500">{{ $product?->numberLabel() }}</p>
                    <p class="mt-1 text-4xl sm:text-5xl font-bold font-mono tracking-wide text-gray-900 break-all">{{ $shown }}</p>
                    @if ($contactNumber !== '')
                        <p class="mt-2 text-base text-gray-500">{{ $product?->contactLabel() }}: <span class="font-mono font-semibold text-gray-700">{{ $contactNumber }}</span></p>
                    @endif

                    <div class="my-5 border-t-2 border-dashed border-indigo-100"></div>

                    <p class="text-sm font-medium text-gray-500">টাকা</p>
                    <p class="mt-1 text-5xl sm:text-6xl font-extrabold text-emerald-600">৳{{ \App\Models\Product::amountText((float) $amount) }}</p>
                </div>
                <p class="text-center text-lg font-semibold text-gray-700">সব ঠিক থাকলে সাবমিট করুন</p>
                <div class="flex gap-3">
                    <button type="button" wire:click="back" class="{{ $prev }}"><i class="bx bx-chevron-left"></i> পিছনে</button>
                    <button type="submit" wire:loading.attr="disabled" class="{{ $next }} !bg-emerald-600 hover:!bg-emerald-700"><i class="bx bx-check"></i> সাবমিট করুন</button>
                </div>
            </form>
        @endif
    </div>

    {{-- Recent requests from this tablet (today, numbers masked — the screen is shared) --}}
    <div id="my-requests" class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-gray-100"><h3 class="text-sm font-semibold text-gray-800">আজকের রিকোয়েস্ট</h3></div>
        <div class="divide-y divide-gray-100">
            @forelse ($mine as $tx)
                <div wire:key="mine-{{ $tx->id }}" class="flex items-center gap-3 px-5 py-3">
                    @if ($tx->logoUrl()) <img src="{{ $tx->logoUrl() }}" alt="" class="w-9 h-9 object-contain shrink-0"> @endif
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-gray-800 truncate">{{ $tx->product?->name ?? $tx->title() }} · <span class="font-mono">{{ \App\Livewire\Customer\Panel::mask($tx->customer_number) }}</span></p>
                        <p class="text-xs text-gray-400">{{ $tx->reference }} · {{ local_time($tx->created_at)?->format('h:i A') }}</p>
                        @if ($why = \App\Services\Transactions\ResponseGuide::forCustomer($tx)) <p class="text-xs text-red-600 mt-0.5">কারণ: {{ $why }}</p> @endif
                    </div>
                    <div class="text-right">
                        <p class="text-sm font-bold text-gray-900">৳{{ number_format((float) $tx->amount, 2) }}</p>
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::statusColor($tx->status) }}">{{ \App\Models\Transaction::statusLabel($tx->status) }}</span>
                    </div>
                </div>
            @empty
                <p class="px-5 py-8 text-center text-sm text-gray-400">আজ এখনো কোন রিকোয়েস্ট নেই।</p>
            @endforelse
        </div>
    </div>

    {{-- A mistake pops up big and short so the customer sees it; goes by itself after 5 s, or tap to close.
         New on every Next / Submit tap ($tries), so the same mistake twice shows twice. The logout box keeps its own line. --}}
    @php $oops = collect($errors->getMessages())->except('logoutPassword')->flatten()->first(); @endphp
    @if ($oops)
        <div wire:key="oops-{{ $tries }}" x-cloak x-data="{ show: true, t: null }"
            x-init="t = setTimeout(() => show = false, 5000)" x-show="show"
            x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 scale-95" x-transition:enter-end="opacity-100 scale-100"
            x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
            @click="show = false; clearTimeout(t)" @keydown.escape.window="show = false"
            class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 p-6" role="alertdialog" aria-live="assertive">
            <div @click.stop class="relative w-full max-w-sm overflow-hidden rounded-3xl bg-white px-6 pt-8 pb-6 text-center shadow-2xl">
                <button type="button" @click="show = false; clearTimeout(t)" aria-label="বন্ধ করুন"
                    class="absolute right-3 top-3 w-10 h-10 inline-flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600"><i class="bx bx-x text-3xl"></i></button>
                <span class="mx-auto w-16 h-16 rounded-full bg-red-100 text-red-600 flex items-center justify-center"><i class="bx bx-error text-4xl"></i></span>
                <p class="mt-4 text-2xl font-bold leading-snug text-gray-900">{{ $oops }}</p>
                <button type="button" @click="show = false; clearTimeout(t)" class="mt-6 w-full py-4 rounded-2xl bg-gray-900 text-white text-lg font-semibold active:scale-[.99]">ঠিক আছে</button>
                {{-- Time left before it goes --}}
                <span class="absolute left-0 bottom-0 h-1.5 bg-red-500 motion-safe:animate-[oops_5s_linear_forwards]" style="width: 100%"></span>
            </div>
        </div>
    @endif

    {{-- The camera, hidden (the owner's choice: a notice at the counter tells customers). Reads a face only on the first two screens,
         and sends its face code only when a new face comes. Nothing shows on the screen for it. --}}
    @if ($faceOn)
        <div wire:ignore aria-hidden="true" class="fixed bottom-0 right-0 w-px h-px overflow-hidden opacity-0 pointer-events-none"
            x-data="{
                on: false, last: null, goneAt: 0, busy: false, timer: null,
                async init() {
                    const awake = () => { try { navigator.wakeLock && navigator.wakeLock.request('screen').catch(() => {}) } catch (e) {} };
                    awake();
                    document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && awake());
                    window.addEventListener('face-reset', () => { this.last = null });
                    for (let i = 0; i < 100 && !window.FaceKit; i++) await new Promise(r => setTimeout(r, 200));
                    if (!window.FaceKit || !FaceKit.supported()) return;
                    try {
                        await FaceKit.ready();
                        await FaceKit.start(this.$refs.v);
                        this.on = true;
                        this.loop();
                    } catch (e) { this.on = false }
                },
                async loop() {
                    clearTimeout(this.timer);
                    if ($wire.step <= 2 && !this.busy && !document.getElementById('face-ask')) {
                        this.busy = true;
                        try {
                            const r = await FaceKit.read(this.$refs.v);
                            if (r.ok) {
                                this.goneAt = 0;
                                if (!this.last || FaceKit.same(this.last, r.embedding) < 0.5) {
                                    this.last = r.embedding;
                                    await $wire.faceSeen(r.embedding, FaceKit.photo(this.$refs.v, r.box));
                                }
                            } else if (r.why === 'none' && this.last) {
                                this.goneAt = this.goneAt || Date.now();
                                if (Date.now() - this.goneAt > 15000) {
                                    this.last = null;
                                    this.goneAt = 0;
                                    if ($wire.step === 1) $wire.faceGone();
                                }
                            }
                        } catch (e) {}
                        this.busy = false;
                    }
                    this.timer = setTimeout(() => this.loop(), 500);
                },
            }">
            <video x-ref="v" id="face-cam" class="w-40 h-30" autoplay muted playsinline></video>
        </div>
    @endif

    {{-- Staff asked (from the customer's page) to save a customer's face on this tablet:
         the camera is live on their screen, they press Capture, then this tablet reads the face. --}}
    @if ($ask)
        <div id="face-ask" wire:key="ask-{{ $ask['token'] }}"
            x-data="{
                token: @js($ask['token']), url: @js(route('customer.face.frame')), own: false, codes: [], photo: null, why: null,
                shooting: false, done: false, timer: null, sendTimer: null, canvas: null, message: 'স্টাফ আপনার চেহারা সেভ করছেন',
                async init() {
                    for (let i = 0; i < 100 && !window.FaceKit; i++) await new Promise(r => setTimeout(r, 200));
                    try {
                        await FaceKit.ready();
                        const shared = document.getElementById('face-cam')?.srcObject;
                        if (shared) { this.$refs.v.srcObject = shared; await this.$refs.v.play().catch(() => {}) }
                        else { await FaceKit.start(this.$refs.v); this.own = true }
                        this.send();
                    } catch (e) { this.message = 'ক্যামেরা চালু হয়নি'; this.why = 'camera' }
                },
                destroy() { this.done = true; clearTimeout(this.timer); clearTimeout(this.sendTimer); if (this.own) FaceKit.stop(this.$refs.v) },
                frame() {
                    const v = this.$refs.v;
                    if (!v || !v.videoWidth) return null;
                    this.canvas ??= document.createElement('canvas');
                    this.canvas.width = 320;
                    this.canvas.height = Math.round(320 * v.videoHeight / v.videoWidth);
                    this.canvas.getContext('2d').drawImage(v, 0, 0, this.canvas.width, this.canvas.height);
                    return this.canvas.toDataURL('image/jpeg', 0.6);
                },
                // A frame to the staff's screen; the answer says when they pressed Capture.
                async send() {
                    if (this.done) return;
                    try {
                        const r = await fetch(this.url, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' },
                            body: JSON.stringify({ token: this.token, frame: this.frame(), state: this.shooting ? (this.why || 'ok:' + this.codes.length) : null }),
                        });
                        const d = await r.json();
                        if (d.stop) { this.done = true; return }
                        if (d.shoot && !this.shooting) { this.shooting = true; this.loop() }
                    } catch (e) {}
                    this.sendTimer = setTimeout(() => this.send(), 400);
                },
                async loop() {
                    if (this.done) return;
                    const r = await FaceKit.read(this.$refs.v, { minSize: 0.22 }).catch(() => ({ ok: false, why: 'none' }));
                    this.why = r.ok ? null : r.why;
                    this.message = ({ none: 'ক্যামেরার দিকে সোজা তাকান', far: 'আরেকটু কাছে আসুন', turned: 'সোজা তাকান', unclear: 'একটু স্থির থাকুন' })[this.why] || 'ঠিক আছে, একটু স্থির থাকুন…';
                    if (r.ok) {
                        if (!this.photo) this.photo = FaceKit.photo(this.$refs.v, r.box);
                        this.codes.push(r.embedding);
                        if (this.codes.length >= 3) {
                            this.done = true;
                            this.message = 'সেভ হচ্ছে…';
                            await $wire.enrollFace(this.token, this.codes, this.photo);
                            return;
                        }
                    }
                    this.timer = setTimeout(() => this.loop(), r.ok ? 700 : 400);
                },
                cancel() { this.done = true; clearTimeout(this.timer); clearTimeout(this.sendTimer); $wire.skipAsk(this.token) },
            }"
            class="fixed inset-0 z-[70] flex items-center justify-center bg-black/40 p-6" role="dialog">
            <div class="w-full max-w-xs rounded-3xl bg-white p-5 text-center shadow-2xl">
                <p class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-red-50 text-sm font-semibold text-red-600">
                    <span class="w-2.5 h-2.5 rounded-full bg-red-500 animate-pulse"></span> Camera on
                </p>
                <p class="mt-2 text-sm text-gray-500">স্টাফ চেহারা সেভ করছেন</p>
                <p class="text-xl font-bold text-gray-900 truncate">{{ $ask['name'] }}</p>
                <div wire:ignore class="relative mx-auto mt-3 w-32 h-32 rounded-full overflow-hidden bg-gray-900 ring-4" :class="done ? 'ring-emerald-500' : (shooting ? 'ring-indigo-400' : 'ring-gray-200')">
                    <video x-ref="v" class="w-full h-full object-cover -scale-x-100" autoplay muted playsinline></video>
                </div>
                <p class="mt-3 text-base font-semibold" :class="why ? 'text-amber-600' : 'text-gray-800'" x-text="shooting || why === 'camera' ? message : 'ক্যামেরার দিকে তাকান'"></p>
                <div x-show="shooting" class="mt-2 flex justify-center gap-2">
                    <template x-for="n in 3"><span class="w-3 h-3 rounded-full" :class="codes.length >= n ? 'bg-emerald-500' : 'bg-gray-200'"></span></template>
                </div>
                <button type="button" @click="cancel()" class="mt-4 w-full py-2.5 rounded-2xl border-2 border-gray-200 text-gray-600 text-base font-medium">বাতিল</button>
            </div>
        </div>
    @endif


    {{-- Logout: staff only (account password) --}}
    <div x-cloak x-data="{ open: @entangle('logoutModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <form wire:submit.prevent="logout" class="w-full max-w-sm bg-white rounded-2xl shadow-2xl p-5 space-y-4" autocomplete="off">
            <div>
                <h2 class="text-base font-semibold text-gray-900">লগআউট (শুধু দোকানের জন্য)</h2>
                <p class="text-sm text-gray-500">এই অ্যাকাউন্টের পাসওয়ার্ড দিন।</p>
            </div>
            <input wire:model="logoutPassword" type="password" autocomplete="new-password" class="w-full rounded-xl border border-gray-300 px-4 py-3 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-200">
            @error('logoutPassword') <p class="text-sm text-red-500">{{ $message }}</p> @enderror
            <div class="flex gap-2">
                <button type="button" @click="open = false; $wire.set('logoutPassword', '')" class="flex-1 py-2.5 rounded-xl border border-gray-300 text-gray-600">বাতিল</button>
                <button type="submit" class="flex-1 py-2.5 rounded-xl bg-red-500 text-white font-semibold hover:bg-red-600">লগআউট</button>
            </div>
        </form>
    </div>
</div>
