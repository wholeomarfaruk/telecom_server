{{-- USSD steps: Builder (rows) · Text (one line a step) · Advanced (the saved JSON).
     $model: the Livewire property holding the steps JSON ('json' in the Library, 'actionSteps' on the action form).
     A mistake only marks the line: the last correct steps stay saved (resources/js/steps-editor.js). --}}
@php $field = 'w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500'; @endphp
<div wire:ignore x-data="stepsEditor($wire.entangle('{{ $model }}'))" class="rounded-xl border border-gray-200 bg-white">
    {{-- Tabs --}}
    <div class="flex items-center gap-1 border-b border-gray-100 px-2 pt-2">
        @foreach (['builder' => ['bx-list-plus', 'Builder'], 'text' => ['bx-text', 'Text'], 'json' => ['bx-code-curly', 'Advanced']] as $key => [$icon, $label])
            <button type="button" @click="show('{{ $key }}')"
                class="inline-flex items-center gap-1 rounded-t-lg px-3 py-1.5 text-xs font-medium border-b-2 -mb-px transition"
                :class="mode === '{{ $key }}' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700'">
                <i class="bx {{ $icon }}"></i> {{ $label }}
            </button>
        @endforeach
        <button type="button" @click="help = !help" class="ml-auto mb-1 w-6 h-6 inline-flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600" title="How it works">
            <i class="bx bx-help-circle"></i>
        </button>
    </div>

    <div class="p-3 space-y-3">
        {{-- What the phone will do, in one line --}}
        <p x-show="rows.length" class="rounded-lg bg-indigo-50/60 px-3 py-2 text-sm font-mono text-indigo-800 break-all" x-text="flow()"></p>

        <div x-show="help" x-cloak class="rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600 space-y-1">
            <p><b>Dial</b>: the code the phone dials first, e.g. <span class="font-mono">*247#</span>. One code with everything in it works too: <span class="font-mono">*555*{number}*{amount}*{PIN}#</span>.</p>
            <p><b>Press</b>: what the phone types on each menu screen, e.g. <span class="font-mono">1</span>, or a chip: Number, Amount, PIN.</p>
            <p><b>Offer list</b>: the screen shows numbered offers. In "Offers" on POS the phone reads all pages here; when one is picked it types that offer's number and goes on. Use it in an action with the code <span class="font-mono">check_offers</span> (or <span class="font-mono">check_offers_amount</span> when the code has {amount}).</p>
            <p><b>Screen should say</b> (optional): words the screen must show before this step, split by commas, e.g. <span class="font-mono">amount</span>. A different screen stops the job safely.</p>
            <p><b>Last step</b>: after this one the money may have gone (usually the PIN). The phone never tries again after it.</p>
            <p>The PIN is filled on the phone and never shown or saved anywhere.</p>
        </div>

        {{-- ── Builder ── --}}
        <div x-show="mode === 'builder'" class="space-y-2">
            <template x-for="(row, i) in rows" :key="i">
                <div class="rounded-lg border p-2.5 space-y-2" :class="problems()[i] ? 'border-red-300 bg-red-50/40' : (row.final ? 'border-emerald-200 bg-emerald-50/30' : 'border-gray-200')">
                    <div class="flex items-center gap-2">
                        <span class="w-6 h-6 shrink-0 rounded-full bg-gray-100 text-gray-600 text-xs font-semibold inline-flex items-center justify-center" x-text="i + 1"></span>
                        <select x-model="row.action" @change="push()" class="rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            <option value="dial">Dial code</option>
                            <option value="reply">Press / type</option>
                            <option value="offers">Offer list</option>
                            <option value="wait">Wait (seconds)</option>
                        </select>
                        <input x-model="row.value" @input.debounce.300ms="push()" type="text" autocomplete="off" spellcheck="false"
                            :placeholder="({ dial: '*247#', wait: '3', offers: 'Next page key: * or # (empty = as the screen says)' })[row.action] ?? '1'"
                            class="{{ $field }} font-mono min-w-0 flex-1">
                        <div class="flex shrink-0">
                            <button type="button" @click="move(i, -1)" :disabled="i === 0" class="w-7 h-7 rounded text-gray-400 hover:bg-gray-100 disabled:opacity-30" title="Up"><i class="bx bx-chevron-up"></i></button>
                            <button type="button" @click="move(i, 1)" :disabled="i === rows.length - 1" class="w-7 h-7 rounded text-gray-400 hover:bg-gray-100 disabled:opacity-30" title="Down"><i class="bx bx-chevron-down"></i></button>
                            <button type="button" @click="remove(i)" class="w-7 h-7 rounded text-gray-400 hover:bg-red-50 hover:text-red-600" title="Remove"><i class="bx bx-trash"></i></button>
                        </div>
                    </div>
                    <div x-show="row.action !== 'wait'" class="flex flex-wrap items-center gap-1.5 pl-8">
                        <template x-for="t in row.action === 'offers' ? [] : tokens.filter(t => ['number', 'amount', 'PIN', 'contact'].includes(t.word))" :key="t.word">
                            <button type="button" @click="insert(i, t.word)" :title="t.hint"
                                class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100">
                                + <span x-text="t.label"></span>
                            </button>
                        </template>
                        <label class="ml-auto inline-flex items-center gap-1.5 text-xs text-gray-600 cursor-pointer select-none">
                            <input type="checkbox" :checked="row.final" @change="setFinal(i)" class="rounded border-gray-300 text-emerald-600 focus:ring-emerald-500">
                            Last step
                        </label>
                    </div>
                    <div x-show="row.action !== 'wait'" class="pl-8">
                        <input x-model="row.expect" @input.debounce.400ms="push()" type="text" autocomplete="off" spellcheck="false"
                            placeholder="Screen should say (optional): amount, pin"
                            class="{{ $field }} text-xs">
                    </div>
                    <p x-show="problems()[i]" x-text="problems()[i]" class="pl-8 text-xs text-red-600"></p>
                </div>
            </template>

            <div x-show="!rows.length" class="rounded-lg border border-dashed border-gray-300 p-4 text-center space-y-2">
                <p class="text-sm text-gray-500">No steps yet. Start from a template:</p>
                <div class="flex flex-wrap justify-center gap-2">
                    <template x-for="(t, key) in templates" :key="key">
                        <button type="button" @click="useTemplate(key)" class="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-100" x-text="t.label"></button>
                    </template>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" @click="add()" class="inline-flex items-center gap-1 rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50">
                    <i class="bx bx-plus"></i> Add step
                </button>
                <button type="button" x-show="rows.length" @click="add('wait')" class="inline-flex items-center gap-1 rounded-lg px-2 py-1.5 text-xs text-gray-500 hover:bg-gray-50">
                    <i class="bx bx-time-five"></i> Add a wait
                </button>
                <template x-if="rows.length">
                    <div class="ml-auto flex gap-1">
                        <template x-for="(t, key) in templates" :key="key">
                            <button type="button" @click="useTemplate(key)" class="rounded px-2 py-1 text-[11px] text-gray-400 hover:bg-gray-50 hover:text-gray-600" x-text="'Template: ' + t.label"></button>
                        </template>
                    </div>
                </template>
            </div>
        </div>

        {{-- ── Text ── --}}
        <div x-show="mode === 'text'" x-cloak class="space-y-2">
            <textarea x-model="text" @input.debounce.400ms="typedText()" rows="9" spellcheck="false"
                class="w-full rounded-lg border px-3 py-2 font-mono text-sm focus:ring-1"
                :class="textProblems.length ? 'border-red-300 focus:border-red-400 focus:ring-red-300' : 'border-gray-300 focus:border-indigo-500 focus:ring-indigo-500'"
                placeholder="dial *247#&#10;press 1&#10;press {number}  > amount&#10;press {amount}  > pin&#10;press {PIN}  !last"></textarea>
            <template x-for="p in textProblems" :key="p.line">
                <p class="text-xs text-red-600"><i class="bx bx-error-circle"></i> <span x-text="p.message"></span></p>
            </template>
            <p class="text-xs text-gray-400">One line a step: <span class="font-mono">dial</span> · <span class="font-mono">press</span> · <span class="font-mono">offers</span> · <span class="font-mono">wait 3</span>.
                After <span class="font-mono">&gt;</span>: words the screen should say. <span class="font-mono">!last</span> marks the last step.
                Values: <span class="font-mono">{number} {amount} {PIN} {contact}</span>.</p>
        </div>

        {{-- ── Advanced (developer) ── --}}
        <div x-show="mode === 'json'" x-cloak class="space-y-2">
            <textarea x-model="rawJson" @input.debounce.500ms="typedJson()" rows="10" spellcheck="false"
                class="w-full rounded-lg border px-3 py-2 font-mono text-xs focus:ring-1"
                :class="jsonProblem ? 'border-red-300 focus:border-red-400 focus:ring-red-300' : 'border-gray-300 focus:border-indigo-500 focus:ring-indigo-500'"></textarea>
            <p x-show="jsonProblem" class="text-xs text-red-600"><i class="bx bx-error-circle"></i> <span x-text="jsonProblem"></span></p>
            <p class="text-xs text-gray-400">For developers: the list that is saved. action: dial · reply · offers · wait — value — expect (regex) — final.</p>
        </div>

        {{-- Not saved while something is wrong --}}
        <p x-show="textProblems.length || jsonProblem" x-cloak class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">
            <i class="bx bx-info-circle"></i> Fix the red line first. Until then the last correct steps are kept (see Builder).
        </p>
    </div>
</div>
