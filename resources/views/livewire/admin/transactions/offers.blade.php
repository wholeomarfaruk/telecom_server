{{-- POS → Offers: operator + number → the phone reads every page of the offer list → pick one --}}
<div>
    @if ($open)
        @php $field = 'w-full rounded-xl border-2 border-gray-300 px-4 py-3 focus:border-indigo-500 focus:ring-0'; @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog" aria-label="Offers" @keydown.escape.window="$wire.set('open', false)">
            <div class="flex max-h-[92vh] w-full max-w-md flex-col rounded-2xl bg-white shadow-2xl">
                <div class="flex items-center gap-2 border-b border-gray-100 px-4 py-3">
                    @if ($check)
                        <button wire:click="again" type="button" title="Back" class="flex h-8 w-8 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100"><i class="bx bx-arrow-back text-xl"></i></button>
                    @endif
                    <div class="min-w-0 flex-1">
                        <h2 class="text-base font-semibold text-gray-900">Offers</h2>
                        @if ($check)
                            <p class="truncate text-xs text-gray-500">{{ $check->rechargeAction?->product?->name }} · <span class="font-mono">{{ $check->customer_number }}</span>@if ($check->amount !== null) · ৳{{ \App\Models\Product::amountText($check->amount) }}@endif</p>
                        @endif
                    </div>
                    <button wire:click="$set('open', false)" type="button" class="flex h-8 w-8 items-center justify-center rounded-full text-gray-400 hover:bg-gray-100" aria-label="Close"><i class="bx bx-x text-xl"></i></button>
                </div>

                @if (! $check)
                    <form wire:submit="check" class="space-y-4 overflow-y-auto p-5" autocomplete="off">
                        @if ($tiles->isEmpty())
                            <p class="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-700">No operator has an offer check yet. Services → the operator's wallet → add an action with the code <span class="font-mono">check_offers</span> and an "Offer list" step.</p>
                        @else
                            <div class="grid grid-cols-3 gap-2">
                                @foreach ($tiles as $tile)
                                    <button type="button" wire:key="offer-tile-{{ $tile->id }}" wire:click="$set('actionId', '{{ $tile->id }}')"
                                        class="flex flex-col items-center gap-1 rounded-xl border p-2.5 text-center {{ (string) $tile->id === $actionId ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-200' : 'border-gray-200 hover:border-indigo-300' }}">
                                        @if ($tile->logoUrl())
                                            <img src="{{ $tile->logoUrl() }}" alt="" class="h-10 w-10 object-contain">
                                        @else
                                            <span class="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-100 font-semibold text-indigo-700">{{ mb_substr($tile->product->name, 0, 1) }}</span>
                                        @endif
                                        <span class="text-xs font-semibold leading-tight text-gray-800">{{ $tile->product->name }}</span>
                                    </button>
                                @endforeach
                            </div>
                            @error('actionId') <p class="text-sm text-red-500">{{ $message }}</p> @enderror
                            <div>
                                <label for="offer-number" class="mb-1 block text-sm font-medium text-gray-700">Customer number</label>
                                <input id="offer-number" wire:model="number" type="text" inputmode="tel" maxlength="25" placeholder="01XXXXXXXXX" class="{{ $field }} font-mono text-xl">
                                @error('number') <p class="mt-1 text-sm text-red-500">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="offer-amount" class="mb-1 block text-sm font-medium text-gray-700">Amount <span class="font-normal text-gray-400">(empty = all offers)</span></label>
                                <input id="offer-amount" wire:model="amount" type="number" inputmode="decimal" min="1" step="0.01" placeholder="৳" class="{{ $field }} text-xl">
                                @error('amount') <p class="mt-1 text-sm text-red-500">{{ $message }}</p> @enderror
                            </div>
                            <button type="submit" wire:loading.attr="disabled" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-base font-semibold text-white hover:bg-indigo-700 disabled:opacity-60">Check offers</button>
                        @endif
                    </form>
                @elseif ($check->status === \App\Models\OfferCheck::PENDING)
                    <div wire:poll.2s class="space-y-2 px-5 py-10 text-center">
                        <i class="bx bx-loader-alt bx-spin text-4xl text-indigo-500"></i>
                        <p class="text-sm font-medium text-gray-800">{{ $check->note }}</p>
                        <p class="text-xs text-gray-500">It turns every page of the list, this can take a minute.</p>
                    </div>
                @elseif ($check->status === \App\Models\OfferCheck::DONE)
                    <div class="flex min-h-0 flex-1 flex-col">
                        <div class="space-y-2 px-4 pt-3">
                            @if ($total > 5)
                                <input wire:model.live.debounce.200ms="find" type="search" placeholder="Search: GB, minute, 199" aria-label="Search offers" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none">
                            @endif
                            <p class="text-xs text-gray-500">{{ $offers->count() === $total ? $total . ' offers' : $offers->count() . ' of ' . $total . ' offers' }}</p>
                            @if ($check->note)
                                <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">The list may not be complete: {{ $check->note }}</p>
                            @endif
                        </div>
                        <div class="min-h-0 flex-1 space-y-1.5 overflow-y-auto px-4 py-3">
                            @forelse ($offers as $i => $offer)
                                <button type="button" wire:key="offer-{{ $check->id }}-{{ $i }}" wire:click="pick({{ $i }})" wire:loading.attr="disabled"
                                    class="flex w-full items-center gap-3 rounded-xl border border-gray-200 px-3 py-2.5 text-left hover:border-indigo-400 hover:bg-indigo-50 disabled:opacity-50">
                                    <span class="min-w-0 flex-1 break-words text-sm text-gray-800">{{ $offer['text'] }}</span>
                                    @if ($offer['price'] !== null)
                                        <span class="shrink-0 text-base font-bold text-indigo-600">৳{{ \App\Models\Product::amountText($offer['price']) }}</span>
                                    @endif
                                </button>
                            @empty
                                <p class="py-6 text-center text-sm text-gray-500">No offer fits. Clear the search, or check again without the amount.</p>
                            @endforelse
                        </div>
                    </div>
                @else
                    <div class="space-y-3 overflow-y-auto p-5">
                        <p class="text-sm font-medium text-gray-800">{{ $check->status === \App\Models\OfferCheck::EMPTY ? 'The operator sent no offer list.' : 'Could not read the offers.' }}</p>
                        @if ($check->note) <p class="text-sm text-gray-600">{{ $check->note }}</p> @endif
                        @foreach ($check->pages ?? [] as $page)
                            <p class="whitespace-pre-line rounded-lg bg-gray-50 p-3 text-sm text-gray-800">{{ $page }}</p>
                        @endforeach
                        <button type="button" wire:click="check" wire:loading.attr="disabled" class="w-full rounded-xl border border-gray-300 px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Check again</button>
                    </div>
                @endif
            </div>
        </div>
    @endif
</div>
