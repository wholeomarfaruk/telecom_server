{{-- On every admin page: a phone stopped at a USSD list and asks which option to press. --}}
<div @can('transaction.manage') wire:poll.4s @endcan x-data="{ later: [] }">
    @if ($asks->isNotEmpty())
        @php $keys = $asks->pluck('ask_id')->all(); @endphp

        {{-- Put aside: a small button brings it back --}}
        <button type="button" wire:key="asks-later-{{ md5(implode('|', $keys)) }}" x-cloak x-show="@js($keys).every(k => later.includes(k))" @click="later = []"
            class="fixed bottom-4 right-4 z-[60] inline-flex items-center gap-2 rounded-full bg-amber-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg hover:bg-amber-600">
            <i class="bx bx-question-mark"></i> The phone is waiting for your answer
        </button>

        {{-- keyed by the questions: a new one opens the popup even when an older one was put aside --}}
        <div wire:key="asks-{{ md5(implode('|', $keys)) }}" x-cloak x-show="! @js($keys).every(k => later.includes(k))" class="fixed inset-0 z-[60] flex items-start sm:items-center justify-center overflow-y-auto bg-gray-900/50 p-3">
            <div class="w-full max-w-md space-y-3">
                @foreach ($asks as $ask)
                    @php
                        $nextKey = \App\Support\UssdMenu::nextKey($ask->ask_screen);
                        $options = array_filter(\App\Support\UssdMenu::options($ask->ask_screen), fn ($n) => (string) $n !== $nextKey, ARRAY_FILTER_USE_KEY);
                    @endphp
                    <div wire:key="ask-{{ $ask->ask_id }}" x-show="! later.includes(@js($ask->ask_id))" role="dialog" aria-label="The phone needs an answer"
                        class="rounded-xl bg-white shadow-xl">
                        <div class="flex items-start gap-3 border-b border-gray-100 px-4 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-semibold text-gray-800">Choose an option for the phone</p>
                                <p class="text-xs text-gray-500">{{ $ask->product?->name }} · <span class="font-mono">{{ $ask->shownNumber() }}</span> · <b class="text-gray-800">৳{{ \App\Models\Product::amountText($ask->amount) }}</b></p>
                            </div>
                            <span class="shrink-0 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700 tabular-nums"
                                x-data="{ left: {{ max(0, (int) now()->diffInSeconds($ask->ask_until, false)) }}, timer: null, destroy() { clearInterval(this.timer) } }"
                                x-init="timer = setInterval(() => left = Math.max(0, left - 1), 1000)" x-text="left + ' s'"
                                wire:ignore></span>
                            <button type="button" @click="later.push(@js($ask->ask_id))" class="text-gray-400 hover:text-gray-600" aria-label="Hide for now"><i class="bx bx-x text-xl"></i></button>
                        </div>

                        <div class="space-y-3 p-4">
                            @if ($options)
                                <div class="max-h-[45vh] space-y-1.5 overflow-y-auto">
                                    @foreach ($options as $number => $text)
                                        <button type="button" wire:click="answer({{ $ask->id }}, @js($ask->ask_id), @js((string) $number))" wire:loading.attr="disabled"
                                            class="flex w-full items-start gap-3 rounded-lg border border-gray-200 px-3 py-2.5 text-left text-sm text-gray-800 hover:border-indigo-400 hover:bg-indigo-50 disabled:opacity-50">
                                            <span class="inline-flex h-6 min-w-6 shrink-0 items-center justify-center rounded bg-gray-100 px-1 text-xs font-bold">{{ $number }}</span>
                                            <span class="min-w-0 break-words">{{ $text }}</span>
                                        </button>
                                    @endforeach
                                </div>
                                <details wire:ignore.self class="text-xs text-gray-500">
                                    <summary class="cursor-pointer">Full screen text</summary>
                                    <p class="mt-1 whitespace-pre-line rounded-lg bg-gray-50 p-2">{{ $ask->ask_screen }}</p>
                                </details>
                            @else
                                <p class="max-h-[45vh] overflow-y-auto whitespace-pre-line rounded-lg bg-gray-50 p-3 text-sm text-gray-800">{{ $ask->ask_screen }}</p>
                            @endif

                            @if ($nextKey !== null)
                                <button type="button" wire:click="answer({{ $ask->id }}, @js($ask->ask_id), @js($nextKey))" wire:loading.attr="disabled"
                                    class="w-full rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-indigo-100 disabled:opacity-50">Next page <span class="font-mono">({{ $nextKey }})</span></button>
                            @endif
                            <form wire:submit="answerTyped({{ $ask->id }}, @js($ask->ask_id))" class="flex gap-2">
                                <input wire:model="typed.{{ $ask->id }}" type="text" inputmode="numeric" maxlength="12" autocomplete="off" placeholder="Or type a number"
                                    class="min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none">
                                <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Send</button>
                            </form>
                            <button type="button" wire:click="cancel({{ $ask->id }}, @js($ask->ask_id))" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50">Choose nothing, close the USSD</button>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
