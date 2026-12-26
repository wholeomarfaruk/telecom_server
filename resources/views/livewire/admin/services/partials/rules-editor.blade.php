{{-- Issue rules: what the phone does when a USSD screen says something. Builder · Advanced (the saved JSON).
     $model: the Livewire property holding the rules JSON ('json' in the Library, 'actionRules' on the action form).
     Script: resources/js/rules-editor.js (issueRules). --}}
@php $field = 'w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500'; @endphp
<div wire:ignore x-data="issueRules($wire.entangle('{{ $model }}'))" class="rounded-xl border border-gray-200 bg-white">
    <div class="flex items-center gap-1 border-b border-gray-100 px-2 pt-2">
        @foreach (['builder' => ['bx-list-plus', 'Builder'], 'json' => ['bx-code-curly', 'Advanced']] as $key => [$icon, $label])
            <button type="button" @click="mode = '{{ $key }}'"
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
        <div x-show="help" x-cloak class="rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600 space-y-1">
            <p>On every USSD screen the phone reads these rules <b>from the top</b>. The first one that fits acts. None fits: the next step goes on.</p>
            <p>Write the words as the screen shows them. A <b>comma means or</b>: <span class="font-mono">wrong pin, invalid pin</span>. Capital or small letters don't matter.</p>
            <p><span class="font-mono">#</span> means any number: <span class="font-mono">within # min</span> fits "within 3.00 minutes".</p>
        </div>

        {{-- ── Builder ── --}}
        <div x-show="mode === 'builder'" class="space-y-2">
            <template x-for="(row, i) in rows" :key="i">
                <div class="rounded-lg border p-2.5 space-y-2" :class="problem(i) ? 'border-red-300 bg-red-50/40' : (hit() === i ? 'border-emerald-300 bg-emerald-50/50' : 'border-gray-200')">
                    <div class="flex items-center gap-2">
                        <span class="w-6 h-6 shrink-0 rounded-full bg-gray-100 text-gray-600 text-xs font-semibold inline-flex items-center justify-center" x-text="i + 1"></span>
                        <span class="text-xs text-gray-500">If the screen says</span>
                        <div class="ml-auto flex shrink-0">
                            <button type="button" @click="move(i, -1)" :disabled="i === 0" class="w-7 h-7 rounded text-gray-400 hover:bg-gray-100 disabled:opacity-30" title="Up"><i class="bx bx-chevron-up"></i></button>
                            <button type="button" @click="move(i, 1)" :disabled="i === rows.length - 1" class="w-7 h-7 rounded text-gray-400 hover:bg-gray-100 disabled:opacity-30" title="Down"><i class="bx bx-chevron-down"></i></button>
                            <button type="button" @click="remove(i)" class="w-7 h-7 rounded text-gray-400 hover:bg-red-50 hover:text-red-600" title="Remove"><i class="bx bx-trash"></i></button>
                        </div>
                    </div>
                    <div class="pl-8 space-y-2">
                        <template x-if="!row.asPattern">
                            <textarea x-model="row.words" @input.debounce.300ms="push()" rows="1" spellcheck="false" placeholder="wrong pin, invalid pin"
                                x-effect="row.words; $nextTick(() => { $el.style.height = 'auto'; if ($el.scrollHeight) $el.style.height = $el.scrollHeight + 2 + 'px'; })"
                                class="{{ $field }} resize-none overflow-hidden"></textarea>
                        </template>
                        <template x-if="row.asPattern">
                            <div class="space-y-1">
                                <input x-model="row.pattern" @input.debounce.300ms="push()" type="text" spellcheck="false" class="{{ $field }} font-mono text-xs">
                                <p class="text-xs text-gray-400">A special pattern, works as it is. <button type="button" @click="useWords(row)" class="font-medium text-indigo-600 hover:underline">Write it as words instead</button></p>
                            </div>
                        </template>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-xs text-gray-500">then</span>
                            <select x-model="row.then" @change="changedThen(row)" class="min-w-0 flex-1 rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                <template x-for="c in choices" :key="c.key"><option :value="c.key" :selected="c.key === row.then" x-text="c.label"></option></template>
                            </select>
                            <input x-show="needsValue(row)" x-model="row.value" @input.debounce.300ms="push()" type="text" autocomplete="off" spellcheck="false"
                                :placeholder="row.then === 'retry' ? 'seconds' : (row.then === 'reply' ? '1' : 'Send Money')"
                                :class="row.then === 'retry' ? 'w-20' : 'w-40'"
                                class="rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm font-mono focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            <span x-show="row.then === 'retry'" class="text-xs text-gray-500">seconds</span>
                        </div>
                        <div x-show="row.then === 'reply'" class="flex flex-wrap gap-1.5">
                            @foreach (['number' => 'Number', 'amount' => 'Amount', 'reference|1' => 'Reference (or 1)', 'PIN' => 'PIN'] as $word => $label)
                                <button type="button" @click="row.value = '{{ '{' . $word . '}' }}'; push()" class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100">+ {{ $label }}</button>
                            @endforeach
                        </div>
                        <p class="text-xs text-gray-400" x-text="hint(row)"></p>
                        <p x-show="problem(i)" x-text="problem(i)" class="text-xs text-red-600"></p>
                    </div>
                </div>
            </template>

            <p x-show="!rows.length" class="rounded-lg border border-dashed border-gray-300 p-4 text-center text-sm text-gray-500">No rules. Add a ready one below, or write your own.</p>

            <div class="flex flex-wrap items-center gap-1.5">
                <button type="button" @click="add()" class="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-white px-3 py-1.5 text-xs font-medium text-indigo-600 hover:bg-indigo-50"><i class="bx bx-plus"></i> Add rule</button>
                <span class="text-xs text-gray-400 ml-1">Ready ones:</span>
                <template x-for="t in templates" :key="t.label">
                    <button type="button" @click="add(t)" class="rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-medium text-gray-600 hover:border-indigo-200 hover:bg-indigo-50 hover:text-indigo-700" x-text="'+ ' + t.label"></button>
                </template>
            </div>

            {{-- Try a screen --}}
            <div class="rounded-lg border border-dashed border-gray-300 p-2.5 space-y-1.5">
                <p class="text-xs font-medium text-gray-600"><i class="bx bx-test-tube text-gray-400"></i> Try it: write what a phone screen said</p>
                <textarea x-model="sample" rows="2" spellcheck="false" placeholder="Sorry, you entered a wrong PIN." class="{{ $field }}"></textarea>
                <p x-show="sample.trim() !== '' && hit() >= 0" class="text-xs text-emerald-700"><i class="bx bx-check"></i> Rule <span x-text="hit() + 1"></span>: <b x-text="hit() >= 0 ? thenLabel(rows[hit()]) : ''"></b></p>
                <p x-show="sample.trim() !== '' && hit() < 0" class="text-xs text-amber-600">No rule fits. The phone goes on with its next step.</p>
            </div>
        </div>

        {{-- ── Advanced ── --}}
        <div x-show="mode === 'json'" x-cloak class="space-y-1.5">
            <textarea x-model="rawJson" @input.debounce.400ms="typedJson()" rows="12" spellcheck="false" class="{{ $field }} font-mono text-xs"></textarea>
            <p class="text-xs text-gray-400">match: a regex · action: reply · reply_option · ask_user · abort · retry · wait</p>
        </div>
        <p x-show="jsonProblem" x-cloak x-text="jsonProblem" class="text-xs text-red-600"></p>
    </div>
</div>
