{{-- Which SMS a rule catches: click words in a real SMS or write them. The saved value is a pattern.
     $model: the Livewire property with the pattern. $props: the form's other properties (does, name, wallets | order).
     $ruleId: the rule being edited. $walletId: a wallet page's own wallet (no ticks there).
     Script: resources/js/rules-editor.js (smsRule); the live try: App\Livewire\Traits\TriesSmsRules. --}}
@php $field = 'w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500'; @endphp
<div wire:ignore x-data="smsRule($wire.entangle('{{ $model }}'), @js($props + ['wallet' => $walletId ?? null]), @js($ruleId))" class="rounded-xl border border-gray-200 bg-white">
    <div class="flex items-center gap-1 border-b border-gray-100 px-2 pt-2">
        <button type="button" @click="mode === 'words' || showWords()" class="inline-flex items-center gap-1 rounded-t-lg px-3 py-1.5 text-xs font-medium border-b-2 -mb-px transition"
            :class="mode === 'words' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700'"><i class="bx bx-list-plus"></i> Builder</button>
        <button type="button" @click="mode = 'pattern'" class="inline-flex items-center gap-1 rounded-t-lg px-3 py-1.5 text-xs font-medium border-b-2 -mb-px transition"
            :class="mode === 'pattern' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700'"><i class="bx bx-code-curly"></i> Advanced</button>
        <button type="button" @click="help = !help" class="ml-auto mb-1 w-6 h-6 inline-flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600" title="How it works"><i class="bx bx-help-circle"></i></button>
    </div>

    <div class="p-3 space-y-3">
        <div x-show="help" x-cloak class="rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600 space-y-1">
            <p>1. Paste a real SMS, or choose one that came. 2. Click the words that are <b>always</b> in this kind of SMS. 3. Choose below what to do with it.</p>
            <p>Every line must be in the SMS. In one line a <b>comma means or</b>: <span class="font-mono">from, received</span>.</p>
            <p>A word also fits its longer form: <span class="font-mono">refund</span> finds "refunded". <span class="font-mono">#</span> means any number.</p>
            <p>A wallet checks its rules in order, the first that fits takes the SMS.</p>
        </div>

        {{-- Ready ones --}}
        <div x-show="mode === 'words' && raw === ''" class="flex flex-wrap items-center gap-1.5">
            <span class="text-xs text-gray-400">Ready ones:</span>
            <template x-for="t in templates" :key="t.label">
                <button type="button" @click="useTemplate(t)" class="rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-medium text-gray-600 hover:border-indigo-200 hover:bg-indigo-50 hover:text-indigo-700" x-text="t.label"></button>
            </template>
        </div>

        {{-- A real SMS --}}
        <div class="space-y-1.5">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-medium text-gray-600">A real SMS</p>
                @can('agent.view')
                    <button type="button" @click="showRecent()" class="text-xs font-medium text-indigo-600 hover:underline"><i class="bx bx-message-square-detail"></i> Choose one that came</button>
                @endcan
            </div>
            <div x-show="recentOpen" x-cloak class="max-h-56 overflow-y-auto rounded-lg border border-gray-200 divide-y divide-gray-100">
                <p x-show="recent === null" class="px-3 py-2 text-xs text-gray-400">Loading…</p>
                <p x-show="recent && !recent.length" class="px-3 py-2 text-xs text-gray-400">No SMS from these wallets yet. Paste one.</p>
                <template x-for="(body, n) in recent ?? []" :key="n">
                    <button type="button" @click="useSms(body)" class="block w-full px-3 py-2 text-left text-xs text-gray-600 hover:bg-indigo-50" x-text="body"></button>
                </template>
            </div>
            <textarea x-model="sample" @input.debounce.400ms="sampleChanged()" rows="2" maxlength="2000" spellcheck="false" placeholder="Paste it here, then click its words" class="{{ $field }}"></textarea>
            <div x-show="sample.trim() !== '' && mode === 'words'" x-cloak class="flex flex-wrap gap-1 rounded-lg bg-gray-50 p-2">
                <template x-for="(t, i) in tokens()" :key="i">
                    <button type="button" @click="pick(i)" :disabled="!t.ok" x-text="t.raw"
                        class="rounded px-1.5 py-0.5 text-xs transition"
                        :class="picked.includes(i) ? 'bg-indigo-600 text-white' : (t.ok ? 'bg-white border border-gray-200 text-gray-700 hover:border-indigo-300' : 'text-gray-400 cursor-default')"></button>
                </template>
            </div>
        </div>

        {{-- Words --}}
        <div x-show="mode === 'words'" class="space-y-2">
            <label class="flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" x-model="every" @change="push()" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Every SMS no other rule took <span class="text-xs text-gray-400">(checked last)</span>
            </label>
            <div x-show="!every" class="space-y-2">
                <template x-for="(line, i) in must" :key="i">
                    <div class="flex items-center gap-2">
                        <span class="w-20 shrink-0 text-xs text-gray-500" x-text="i === 0 ? 'SMS must say' : 'and also'"></span>
                        <input x-model="line.words" @input.debounce.300ms="typed(line)" type="text" autocomplete="off" spellcheck="false" :placeholder="i === 0 ? 'cash out' : 'from, received'" class="{{ $field }} min-w-0 flex-1">
                        <button type="button" @click="removeLine(i)" class="w-7 h-7 shrink-0 rounded text-gray-400 hover:bg-red-50 hover:text-red-600" title="Remove"><i class="bx bx-x"></i></button>
                    </div>
                </template>
                <div class="flex items-center gap-2">
                    <span class="w-20 shrink-0 text-xs text-gray-500">but not</span>
                    <input x-model="not" @input.debounce.300ms="typed()" type="text" autocomplete="off" spellcheck="false" placeholder="optional, e.g. failed" class="{{ $field }} min-w-0 flex-1">
                    <span class="w-7 shrink-0"></span>
                </div>
                <button type="button" @click="addLine()" class="text-xs font-medium text-indigo-600 hover:underline"><i class="bx bx-plus"></i> One more that must be there</button>
            </div>
            <p x-show="kept" class="text-xs text-gray-400">An older rule shown as words. It stays exactly as it was unless you change the words.</p>
        </div>

        {{-- Advanced --}}
        <div x-show="mode === 'pattern'" x-cloak class="space-y-1">
            <input x-model="raw" @input.debounce.400ms="typedRaw()" type="text" spellcheck="false" placeholder="(?i)cash\s*out.*from" class="{{ $field }} font-mono text-xs">
            <p class="text-xs text-gray-400">Regex. <code>(?i)</code> = ignore case · <code>.*</code> = anything · <code>a|b</code> = either · <code>.</code> alone = every SMS</p>
        </div>

        <p x-show="problem()" x-cloak x-text="problem()" class="text-xs text-red-600"></p>

        {{-- What it does with real SMS --}}
        <div x-show="result" x-cloak class="rounded-lg bg-gray-50 px-3 py-2 text-xs space-y-1" :class="checking && 'opacity-60'">
            <template x-if="result && result.fits !== null">
                <div class="space-y-1">
                    <p :class="result.fits ? 'text-emerald-700' : 'text-amber-600'"><i class="bx" :class="result.fits ? 'bx-check' : 'bx-x'"></i> <span x-text="result.fits ? 'This rule fits this SMS.' : 'This rule does not fit this SMS.'"></span></p>
                    <template x-for="e in result.earlier" :key="e"><p class="text-amber-600">But an earlier rule takes it first: <b x-text="e"></b></p></template>
                    <p x-show="result.fits && result.read" class="text-gray-600">
                        Reads: Amount <b x-text="result.read?.amount ?? '—'"></b> · Number <b x-text="result.read?.number ?? result.read?.number_hint ?? '—'"></b> · TrxID <b x-text="result.read?.trx_id ?? '—'"></b> · Balance <b x-text="result.read?.balance ?? '—'"></b>
                    </p>
                    <p x-show="result.fits && (result.read?.amount ?? null) === null" class="text-amber-600">No amount found in it, so it can't be counted as money in.</p>
                </div>
            </template>
            <template x-if="result?.recent?.total">
                <div class="space-y-1">
                    <p class="text-gray-600">Fits <b x-text="result.recent.fits"></b> of the last <span x-text="result.recent.total"></span> real SMS.</p>
                    <template x-for="(b, n) in result.recent.examples" :key="n"><p class="truncate text-gray-400" :title="b" x-text="b"></p></template>
                </div>
            </template>
        </div>
    </div>
</div>
