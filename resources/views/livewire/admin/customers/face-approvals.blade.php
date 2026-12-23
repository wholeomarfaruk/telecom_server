{{-- New faces from the customer panel's camera: staff link each to a customer, or remove it. --}}
<div x-data x-init="$store.pageName = { name: 'Customer faces', slug: 'customer-faces' }">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
        <div class="flex items-center gap-3">
            <a href="{{ route('admin.customers.index') }}" wire:navigate title="Customers"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 bg-white border border-gray-200 hover:bg-gray-50"><i class="bx bx-arrow-back"></i></a>
            <div>
                <h1 class="text-xl font-semibold text-gray-900">Customer faces</h1>
                <p class="text-sm text-gray-500">The counter tablet's camera knows {{ $known }} {{ \Illuminate\Support\Str::plural('customer', $known) }}. It only brings up their numbers; money is always sent here.</p>
            </div>
        </div>
    </div>

    <div class="grid xl:grid-cols-[1fr_20rem] gap-5">
        {{-- New faces --}}
        <div>
            <h2 class="text-sm font-semibold text-gray-800 mb-2">New faces ({{ $faces->total() }})</h2>
            <div class="grid sm:grid-cols-2 2xl:grid-cols-3 gap-3">
                @forelse ($faces as $f)
                    <div wire:key="face-{{ $f->id }}" class="bg-white rounded-2xl border border-gray-200 p-4">
                        <div class="flex gap-3">
                            @if ($f->photoUrl())
                                <img src="{{ $f->photoUrl() }}" alt="" class="w-20 h-20 rounded-xl object-cover bg-gray-100 shrink-0">
                            @else
                                <span class="w-20 h-20 rounded-xl bg-gray-100 text-gray-300 flex items-center justify-center shrink-0"><i class="bx bx-face text-4xl"></i></span>
                            @endif
                            <div class="min-w-0 text-sm">
                                <p class="text-gray-800">Seen on {{ $f->seen }} {{ \Illuminate\Support\Str::plural('request', $f->seen) }}</p>
                                @if ($tx = $f->transaction)
                                    <p class="text-xs text-gray-500">{{ $tx->product?->name }} · <span class="font-mono">{{ $tx->customer_number }}</span> · ৳{{ number_format((float) $tx->amount, 2) }}</p>
                                    <p class="text-xs text-gray-400">{{ $tx->reference }} · {{ local_time($tx->created_at)?->diffForHumans() }}</p>
                                @else
                                    <p class="text-xs text-gray-400">{{ local_time($f->created_at)?->diffForHumans() }}</p>
                                @endif
                            </div>
                        </div>
                        @if ($canEdit)
                            <div class="mt-3 space-y-2">
                                @if ($f->suggested)
                                    <button type="button" wire:click="link({{ $f->id }})"
                                        class="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">
                                        <i class="bx bx-link"></i> This is {{ $f->suggested->display_name }}
                                    </button>
                                @endif
                                <div class="flex gap-2">
                                    <button type="button" wire:click="pick({{ $f->id }})" class="flex-1 px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">
                                        {{ $f->suggested ? 'Someone else' : 'Pick customer' }}
                                    </button>
                                    <button type="button" wire:click="reject({{ $f->id }})" wire:confirm="Remove this face? Its photo goes too."
                                        class="px-3 py-2 text-sm font-medium text-red-600 bg-white border border-red-200 rounded-lg hover:bg-red-50">Remove</button>
                                </div>
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="sm:col-span-2 2xl:col-span-3 bg-white rounded-2xl border border-gray-200 px-4 py-12 text-center text-sm text-gray-400">
                        No new faces. When the tablet sees someone it doesn't know on a request, they show here to link to the customer.
                    </p>
                @endforelse
            </div>
            <div class="mt-3">{{ $faces->links() }}</div>
        </div>

        {{-- Settings + lately linked --}}
        <div class="space-y-5">
            <form wire:submit="saveSettings" class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3 text-sm">
                <h2 class="font-semibold text-gray-800">Camera</h2>
                <label class="flex items-center gap-2">
                    <input type="checkbox" wire:model="enabled" @disabled(! $canEdit) class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                    <span class="text-gray-700">Know customers by face on the customer panel</span>
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-gray-500 mb-1">How sure before it shows their numbers</span>
                    <select wire:model="threshold" @disabled(! $canEdit) class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        @foreach (\App\Livewire\Admin\Customers\FaceApprovals::THRESHOLDS as $v => $label)
                            <option value="{{ $v }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <p class="text-xs text-gray-500">Keep a notice at the counter, e.g. "এই কাউন্টারে ক্যামেরা গ্রাহকের চেহারা চিনে নেয়।"</p>
                @if ($canEdit)
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                @endif
            </form>

            <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
                <h2 class="px-4 py-3 border-b border-gray-100 text-sm font-semibold text-gray-800">Linked lately</h2>
                <div class="divide-y divide-gray-100">
                    @forelse ($recent as $r)
                        <a href="{{ route('admin.customers.show', $r->profile_id) }}" wire:navigate wire:key="rl-{{ $r->id }}" class="flex items-center gap-3 px-4 py-2.5 hover:bg-gray-50">
                            @if ($r->photoUrl())
                                <img src="{{ $r->photoUrl() }}" alt="" class="w-9 h-9 rounded-lg object-cover bg-gray-100">
                            @else
                                <span class="w-9 h-9 rounded-lg bg-gray-100 text-gray-300 flex items-center justify-center"><i class="bx bx-face text-xl"></i></span>
                            @endif
                            <span class="min-w-0 text-sm">
                                <span class="block text-gray-800 truncate">{{ $r->profile?->display_name }}</span>
                                <span class="block text-xs text-gray-400">{{ ['tablet' => 'Saved on the tablet', 'admin' => 'Captured by staff', 'kiosk' => 'Linked from a request'][$r->source] ?? $r->source }}{{ $r->approver ? ' · ' . $r->approver->name : '' }}</span>
                            </span>
                        </a>
                    @empty
                        <p class="px-4 py-6 text-center text-xs text-gray-400">None yet.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    {{-- Pick the customer a face belongs to --}}
    @if ($pickFor)
        <div class="fixed inset-0 z-50 flex items-start sm:items-center justify-center bg-black/50 p-4" wire:click.self="pick(null)">
            <div class="w-full max-w-md bg-white rounded-2xl shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
                    <h2 class="text-base font-semibold text-gray-900">Whose face is it?</h2>
                    <button type="button" wire:click="pick(null)" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
                </div>
                <div class="p-4">
                    <input wire:model.live.debounce.300ms="pickSearch" type="search" autofocus placeholder="Name or any of their numbers"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                    <div class="mt-3 max-h-80 overflow-y-auto divide-y divide-gray-100">
                        @forelse ($results as $p)
                            <button type="button" wire:click="link({{ $pickFor }}, {{ $p->id }})" wire:key="pk-{{ $p->id }}" class="w-full flex items-center justify-between gap-3 px-2 py-2.5 text-left hover:bg-gray-50 rounded-lg">
                                <span class="text-sm text-gray-800">{{ $p->display_name }}</span>
                                <span class="text-xs font-mono text-gray-400">{{ $p->phone }}</span>
                            </button>
                        @empty
                            <p class="px-2 py-6 text-center text-sm text-gray-400">{{ mb_strlen($pickSearch) < 2 ? 'Type a name or number.' : 'No customer found.' }}</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
