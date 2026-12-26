/**
 * Rule builders for admins, no regex needed (Library, wallet page, action form):
 *   issueRules  what the phone does when a USSD screen says "wrong pin", "duplicate" …
 *   smsRule     which SMS a rule catches: click the words in a real SMS, or write them
 * Both save what was saved before (the rules JSON / the pattern). A rule that isn't touched
 * keeps its pattern letter for letter; one that words can't say opens as a pattern.
 */
import { friendlyValue, storedValue } from './steps-editor';
import { compile, matchToWords, patternToSms, phrases, smsSummary, smsToPattern, wordsToMatch } from './rule-words';

// ── Issue rules ────────────────────────────────────────────────────

/** What staff read → what is stored. */
export const THEN = [
    { key: 'abort', label: 'Stop: it failed', hint: 'Nothing was sent. The request is marked failed.' },
    { key: 'wait', label: 'Stop and wait for the SMS', hint: 'After the PIN, the wallet SMS decides. Before the PIN it counts as failed.' },
    { key: 'wait_always', label: 'Wait for the SMS, even before the PIN', hint: 'For "same request again" notices: it most likely went already.' },
    { key: 'retry', label: 'Try again later', hint: 'Once more, after these seconds. Never after the PIN.' },
    { key: 'reply', label: 'Type this', hint: 'Types it and goes on, e.g. a reference the screen asks for.' },
    { key: 'reply_option', label: 'Choose the menu line that says', hint: 'Finds the line with this text and presses its number.' },
    { key: 'ask_user', label: 'Ask staff (popup)', hint: 'The phone waits; staff choose an option in a popup. No answer: Check.' },
];

/** Lines 1 and 2 of a numbered list, and no "success" (same as LibrarySeeder::OFFER_LIST). */
const OFFER_LIST = String.raw`(?is)^(?!.*success)(.*\n)?\s*1\s*[.):-]\s*\S.*\n\s*2\s*[.):-]\s*\S`;

export const ISSUE_TEMPLATES = [
    { label: 'Wrong PIN', words: 'wrong pin, incorrect pin, invalid pin', then: 'abort', value: '' },
    { label: 'Low balance', words: 'insufficient, not enough balance, not have sufficient', then: 'abort', value: '' },
    { label: 'Wrong number', words: 'invalid number, invalid account, not registered, does not exist', then: 'abort', value: '' },
    { label: 'Limit crossed', words: 'limit exceed, amount exceed, not within limit', then: 'abort', value: '' },
    { label: 'Network trouble', words: 'connection problem, invalid mmi', then: 'retry', value: '5' },
    { label: 'Same request again', words: 'duplicate, within # min, try after # min, try again after # min', then: 'wait_always', value: '' },
    { label: 'Being processed', words: 'under process, sent for processing', then: 'wait', value: '' },
    { label: 'Offer list (ask staff)', pattern: OFFER_LIST, then: 'ask_user', value: '' },
    { label: 'Asks a reference', words: 'reference', then: 'reply', value: '{reference|1}' },
];

const NEEDS_VALUE = ['retry', 'reply', 'reply_option'];

/** Stored rule → row. `orig` is kept: the pattern only changes when its words do. */
export function toRuleRow(rule) {
    const { match, action, value, ...extra } = rule ?? {};
    const words = matchToWords(match);
    const always = action === 'wait' && String(value ?? '').trim().toLowerCase() === 'always';
    return {
        asPattern: words === null,
        words: words ?? '',
        pattern: String(match ?? ''),
        orig: words === null ? null : { words, match },
        then: always ? 'wait_always' : (action ?? 'abort'),
        value: NEEDS_VALUE.includes(action) ? friendlyValue(value ?? '') : '',
        extra,
    };
}

export function rowMatch(row) {
    if (row.asPattern) return String(row.pattern ?? '').trim();
    return row.orig && row.orig.words === row.words ? row.orig.match : wordsToMatch(row.words);
}

export function toStoredRule(row) {
    const rule = { ...row.extra, match: rowMatch(row), action: row.then === 'wait_always' ? 'wait' : row.then };
    if (row.then === 'wait_always') rule.value = 'always';
    const value = String(row.value ?? '').trim();
    if (NEEDS_VALUE.includes(row.then) && value !== '') rule.value = row.then === 'reply' ? storedValue(value) : value;
    return rule;
}

/** What is wrong with a rule, in plain words ('' = fine). */
export function ruleProblem(row, index) {
    const n = `Rule ${index + 1}: `;
    const match = rowMatch(row);
    if (!match) return n + 'write the words the screen shows, e.g. wrong pin';
    if (row.asPattern && !compile(match)) return n + 'this pattern has a sign that does not work.';
    if (!row.asPattern && phrases(row.words).some((p) => [...p].length < 2)) return n + 'one letter fits almost every screen. Write a whole word.';
    if (!THEN.some((t) => t.key === row.then)) return n + 'choose what to do then.';
    const value = String(row.value ?? '').trim();
    if (row.then === 'reply' && value === '') return n + 'write what to type, e.g. 1';
    if (row.then === 'reply_option' && value === '') return n + 'write the text of the menu line, e.g. Send Money';
    if (row.then === 'retry' && value !== '' && !/^([1-9]|[1-5]\d|60)$/.test(value)) return n + 'seconds from 1 to 60.';
    return '';
}

export function issueRules(entangled) {
    return {
        json: entangled,
        mode: 'builder',
        rows: [],
        rawJson: '',
        jsonProblem: '',
        help: false,
        sample: '',
        choices: THEN,
        templates: ISSUE_TEMPLATES,
        lastOut: null,

        init() {
            this.load(this.json);
            this.$watch('json', (v) => { if (v !== this.lastOut) this.load(v); });
        },
        load(json) {
            this.lastOut = json;
            this.rawJson = String(json ?? '');
            let list = null;
            try { list = JSON.parse(json || '[]'); } catch { /* shown below */ }
            if (!Array.isArray(list)) {
                this.rows = [];
                this.jsonProblem = 'This JSON could not be read. Fix it here, or start again in Builder.';
                this.mode = 'json';
                return;
            }
            this.rows = list.map(toRuleRow);
            this.jsonProblem = '';
        },
        push() {
            this.lastOut = JSON.stringify(this.rows.map(toStoredRule), null, 2);
            this.json = this.lastOut;
            this.rawJson = this.lastOut;
            this.jsonProblem = '';
        },
        problem(i) { return ruleProblem(this.rows[i], i); },
        hint(row) { return THEN.find((t) => t.key === row.then)?.hint ?? ''; },
        needsValue(row) { return NEEDS_VALUE.includes(row.then); },
        changedThen(row) {
            row.value = row.then === 'retry' ? '5' : '';
            this.push();
        },
        add(template = null) {
            // An untouched empty row is used first.
            const last = this.rows[this.rows.length - 1];
            if (last && !last.asPattern && last.words.trim() === '' && !last.orig) this.rows.pop();
            this.rows.push({ asPattern: !!template?.pattern, words: template?.words ?? '', pattern: template?.pattern ?? '', orig: null, then: template?.then ?? 'abort', value: template?.value ?? '', extra: {} });
            this.push();
        },
        remove(i) { this.rows.splice(i, 1); this.push(); },
        move(i, by) {
            const j = i + by;
            if (j < 0 || j >= this.rows.length) return;
            [this.rows[i], this.rows[j]] = [this.rows[j], this.rows[i]];
            this.push();
        },
        /** A pattern row → words, written new. */
        useWords(row) {
            row.asPattern = false;
            row.words = '';
            row.orig = null;
            this.push();
        },
        /** The rule that acts on the pasted screen (the first that fits); -1 = none. */
        hit() {
            if (this.sample.trim() === '') return -1;
            return this.rows.findIndex((r) => { const m = rowMatch(r); return m !== '' && !!compile(m)?.test(this.sample); });
        },
        thenLabel(row) {
            const label = THEN.find((t) => t.key === row.then)?.label ?? row.then;
            return this.needsValue(row) && row.value ? `${label} "${row.value}"` : label;
        },
        typedJson() {
            let list;
            try { list = JSON.parse(this.rawJson); } catch (e) { this.jsonProblem = 'Not valid JSON yet: ' + e.message; return; }
            if (!Array.isArray(list)) { this.jsonProblem = 'It must be a list: [ { … }, { … } ]'; return; }
            const rows = list.map(toRuleRow);
            const bad = rows.map(ruleProblem).find((p) => p);
            if (bad) { this.jsonProblem = bad; return; }
            this.jsonProblem = '';
            this.rows = rows;
            this.lastOut = JSON.stringify(list, null, 2);
            this.json = this.lastOut;
        },
    };
}

// ── SMS rule ───────────────────────────────────────────────────────

export const SMS_TEMPLATES = [
    { label: 'Cash out received', name: 'Cash out received', does: 'money_in', must: ['cash out', 'from, received'], not: '' },
    { label: 'Send money received', name: 'Send money received', does: 'money_in', must: ['you have received, money received, received tk, received bdt, received ৳'], not: '' },
    { label: 'Commission / cashback', name: 'Commission', does: 'balance', must: ['commission, cashback, incentive'], not: '' },
    { label: 'Money sent back (failed)', name: 'Refund', does: 'refund', must: ['credited back, refund, reversed, reversal'], not: '' },
    { label: 'Not about money', name: 'Notice', does: 'ignore', must: ['otp, verification code, security code'], not: 'trx, txn, transaction' },
    { label: 'Every other SMS: our request succeeded', name: 'Our request succeeded', does: 'confirm', every: true, must: [''], not: '' },
];

const CLEAN = /^[^\p{L}\p{N}\p{M}৳]+|[^\p{L}\p{N}\p{M}৳]+$/gu;

/** The SMS as clickable words. Numbers change in every SMS, so they can't be picked. */
export function smsTokens(text) {
    return String(text ?? '').trim().split(/\s+/).filter((t) => t !== '').map((raw) => {
        const word = raw.replace(CLEAN, '');
        return { raw, word, ok: word !== '' && !/[\p{N},]/u.test(word), ends: /[^\p{L}\p{N}\p{M}৳]$/u.test(raw), starts: /^[^\p{L}\p{N}\p{M}৳]/u.test(raw) };
    });
}

/** Picked words next to each other make one phrase: [cash][out] … [from] → "cash out", "from". */
export function pickedPhrases(tokens, picked) {
    const out = [];
    let run = [];
    const close = () => { if (run.length) out.push(run.join(' ').toLowerCase()); run = []; };
    tokens.forEach((t, i) => {
        if (!picked.includes(i) || t.starts) close();
        if (!picked.includes(i)) return;
        run.push(t.word);
        if (t.ends) close();
    });
    close();
    return [...new Set(out)];
}

/** props: which Livewire properties the form uses { does, name, wallets | wallet + order }; ruleId = the rule being edited. */
export function smsRule(entangled, props, ruleId) {
    return {
        pattern: entangled,
        mode: 'words',
        every: false,
        must: [{ words: '', picked: false }],
        not: '',
        kept: false,          // an older pattern, still saved letter for letter
        raw: '',
        help: false,
        sample: '',
        picked: [],
        recent: null,
        recentOpen: false,
        result: null,
        checking: false,
        templates: SMS_TEMPLATES,
        lastOut: null,
        asked: 0,

        init() {
            this.load(this.pattern);
            this.$watch('pattern', (v) => { if (v !== this.lastOut) { this.load(v); this.check(); } });
            // Other wallets ticked, or another place in the list: the answer changes.
            this.$watch(`$wire.${props.wallets ?? props.order}`, () => this.check());
        },
        load(pattern) {
            this.lastOut = pattern;
            this.raw = String(pattern ?? '');
            this.picked = [];
            this.result = null;
            const s = patternToSms(pattern);
            this.mode = s ? 'words' : 'pattern';
            this.every = !!s?.every;
            this.must = (s?.must ?? ['']).map((words) => ({ words, picked: false }));
            this.not = s?.not ?? '';
            this.kept = !!s && this.raw !== '' && smsToPattern(s) !== this.raw && !s.every;
        },
        push() {
            this.lastOut = smsToPattern({ every: this.every, must: this.must.map((m) => m.words), not: this.not });
            this.pattern = this.lastOut;
            this.raw = this.lastOut;
            this.kept = false;
            this.check();
        },
        typedRaw() {
            this.lastOut = this.raw.trim();
            this.pattern = this.lastOut;
            this.check();
        },
        /** Pattern tab → words tab, when words can say it. */
        showWords() {
            if (patternToSms(this.raw.trim())) { this.load(this.raw.trim()); return; }
            if (!confirm('This pattern cannot be shown as words. Write it new with words?')) return;
            this.mode = 'words';
            this.every = false;
            this.must = [{ words: '', picked: false }];
            this.not = '';
            this.push();
        },
        problem() {
            if (this.mode === 'pattern') return this.raw.trim() !== '' && !compile(this.raw.trim()) ? 'This pattern has a sign that does not work.' : '';
            if (this.every) return '';
            const all = [...this.must.map((m) => m.words), this.not].flatMap(phrases);
            if (all.some((p) => [...p].length < 2 && p !== '৳')) return 'One letter fits almost every SMS. Write a whole word.';
            if (!this.must.some((m) => phrases(m.words).length) && phrases(this.not).length) return 'Write at least one word the SMS must have.';
            return this.lastOut.length > 500 ? 'Too many words for one rule. Make two rules.' : '';
        },
        summary() { return this.raw.trim() === '' ? '' : smsSummary(this.raw.trim()); },

        // ── Words ──
        typed(line = null) { if (line) line.picked = false; this.push(); },
        addLine() { this.must.push({ words: '', picked: false }); },
        removeLine(i) {
            this.must.splice(i, 1);
            if (!this.must.length) this.must.push({ words: '', picked: false });
            this.picked = [];
            this.must.forEach((m) => (m.picked = false));
            this.push();
        },
        useTemplate(t) {
            this.mode = 'words';
            this.every = !!t.every;
            this.must = t.must.map((words) => ({ words, picked: false }));
            this.not = t.not;
            this.picked = [];
            if (!String(this.$wire.get(props.name) ?? '').trim()) this.$wire.set(props.name, t.name, false);
            this.$wire.set(props.does, t.does);
            this.push();
        },

        // ── A real SMS ──
        tokens() { return smsTokens(this.sample); },
        sampleChanged() {
            this.picked = [];
            this.must.forEach((m) => (m.picked = false));   // words picked from the last SMS stay
            this.check();
        },
        pick(i) {
            this.mode = 'words';
            this.every = false;
            this.picked = this.picked.includes(i) ? this.picked.filter((x) => x !== i) : [...this.picked, i];
            const own = this.must.filter((m) => !m.picked && m.words.trim() !== '');
            const lines = pickedPhrases(this.tokens(), this.picked).map((words) => ({ words, picked: true }));
            this.must = [...own, ...lines];
            if (!this.must.length) this.must = [{ words: '', picked: false }];
            this.push();
        },
        wallets() { return props.wallet ? [props.wallet] : (this.$wire.get(props.wallets) ?? []); },
        async showRecent() {
            this.recentOpen = !this.recentOpen;
            if (!this.recentOpen) return;
            this.recent = null;
            this.recent = await this.$wire.recentSmsForRule(this.wallets());
        },
        useSms(body) {
            this.sample = body;
            this.recentOpen = false;
            this.sampleChanged();
        },
        /** The server tries it: what is read, and whether an earlier rule takes the SMS first. */
        check() {
            clearTimeout(this.timer);
            this.asked++;   // an answer still on its way is for the old words
            this.timer = setTimeout(() => this.runCheck(), 500);
        },
        async runCheck() {
            const pattern = this.raw.trim();
            if (pattern === '' || this.problem()) { this.result = null; this.checking = false; return; }
            const asked = this.asked;
            this.checking = true;
            const result = await this.$wire.trySmsRule(this.sample.slice(0, 2000), pattern, this.wallets(), ruleId, props.order ? Number(this.$wire.get(props.order)) || 0 : null);
            if (asked !== this.asked) return;   // changed meanwhile
            this.checking = false;
            this.result = result;
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('issueRules', issueRules);
    window.Alpine.data('smsRule', smsRule);
    window.Alpine.magic('smsWords', () => smsSummary);
});
