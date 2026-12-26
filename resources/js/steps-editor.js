/**
 * USSD steps editor (Library + action form): Builder (rows), Text (one line a step) and
 * Advanced (the JSON that is saved). All three show the same steps. A mistake in Text or
 * JSON only marks that line red: the last correct steps stay saved, nothing breaks.
 *
 * Stored:  [{ "action": "dial|reply|wait|offers", "value": "*247#", "expect": "(?i)send\\s*money", "final": true }]
 * Shown:   {number} {amount} {PIN} {contact} {type} {reference} instead of {{msisdn}} …,
 *          "send money, receiver" instead of the regex.
 *
 * Text:    dial *247#        > send money
 *          press 1           > receiver, number
 *          press {number}    > amount
 *          press {amount}    > pin
 *          press {PIN}       !last
 *          wait 3
 *          offers            > pin        (a list to pick from; "offers *" = * for the next page)
 */

const TOKENS = [
    { word: 'number', key: 'msisdn', label: 'Number', hint: "customer's number / meter" },
    { word: 'amount', key: 'amount', label: 'Amount', hint: 'the amount' },
    { word: 'PIN', key: 'PIN', label: 'PIN', hint: 'the SIM PIN (filled on the phone, never shown)' },
    { word: 'contact', key: 'contact', label: 'Contact', hint: 'contact number (DPDC token SMS)' },
    { word: 'type', key: 'type', label: 'Type', hint: 'prepaid / postpaid / personal / agent' },
    { word: 'reference', key: 'reference', label: 'Reference', hint: "staff's reference" },
];

const VERBS = { dial: 'dial', press: 'reply', type: 'reply', reply: 'reply', send: 'reply', wait: 'wait', offers: 'offers', offer: 'offers', list: 'offers' };

/** {{msisdn}} → {number}, {{reference|1}} → {reference|1}. */
export function friendlyValue(value) {
    return String(value ?? '').replace(/\{\{\s*(\w+)\s*(\|[^}]*)?\}\}/g, (m, key, def) => {
        const t = TOKENS.find((x) => x.key.toLowerCase() === key.toLowerCase());
        return '{' + (t ? t.word : key) + (def ?? '') + '}';
    });
}

/** {number} → {{msisdn}}; a {{…}} already written stays. */
export function storedValue(value) {
    return String(value ?? '').replace(/\{\{[^}]*\}\}|\{\s*(\w+)\s*(\|[^}]*)?\}/g, (m, word, def) => {
        if (!word) return m;
        const t = TOKENS.find((x) => x.word.toLowerCase() === word.toLowerCase() || x.key.toLowerCase() === word.toLowerCase());
        return '{{' + (t ? t.key : word) + (def ?? '') + '}}';
    });
}

const PLAIN = /^[\p{L}\p{N} .'\-]+$/u;

/** "(?i)send\s*money|receiver" → "send money, receiver"; a real regex stays as it is. */
export function friendlyExpect(regex) {
    if (!regex) return '';
    const body = String(regex).replace(/^\(\?i\)/, '');
    const parts = body.split('|').map((p) => p.replace(/\\s[*+]/g, ' ').replace(/\\\./g, '.').trim());
    return parts.every((p) => p !== '' && PLAIN.test(p)) ? parts.join(', ') : String(regex);
}

/** "send money, receiver" → "(?i)send\s*money|receiver"; something with regex signs stays as written. */
export function storedExpect(words) {
    const text = String(words ?? '').trim();
    if (text === '') return null;
    const parts = text.split(/\s*[,|]\s*/).filter((p) => p !== '');
    if (!parts.every((p) => PLAIN.test(p))) return text;   // written as a regex
    return '(?i)' + parts.map((p) => p.trim().replace(/[.]/g, '\\.').replace(/\s+/g, '\\s*')).join('|');
}

/** Problems with one step, in plain words ('' = fine). */
export function stepProblem(step, index) {
    const n = index + 1;
    if (!['dial', 'reply', 'wait', 'offers'].includes(step.action)) return `Step ${n}: choose Dial, Press, Offer list or Wait.`;
    if (step.action === 'offers' && index === 0) return `Step ${n}: dial the code first, then the offer list.`;
    if (step.action === 'offers' && !/^([*#]|\d{1,2})?$/.test(String(step.value ?? '').trim())) return `Step ${n}: the next page key is * or # or a number. Empty = as the screen says.`;
    if (step.action === 'dial' && !String(step.value ?? '').trim()) return `Step ${n}: write the code to dial, e.g. *247#`;
    if (step.action === 'reply' && !String(step.value ?? '').trim()) return `Step ${n}: write what to press or type, e.g. 1 or {number}`;
    if (step.action === 'wait' && !/^\d+(\.\d+)?$/.test(String(step.value ?? '').trim())) return `Step ${n}: wait needs seconds, e.g. 3`;
    if (step.action === 'dial' && index > 0) return `Step ${n}: Dial can only be the first step.`;
    const expect = storedExpect(step.expect);
    if (expect) {
        try { new RegExp(expect.replace(/^\(\?i\)/, ''), 'i'); } catch { return `Step ${n}: "Screen should say" has a sign that doesn't work. Use plain words, split by commas.`; }
    }
    const open = (String(step.value ?? '').match(/\{/g) || []).length;
    const close = (String(step.value ?? '').match(/\}/g) || []).length;
    if (open !== close) return `Step ${n}: a { } is not closed.`;
    return '';
}

/** Rows (friendly) → stored list. */
export function toStored(rows) {
    return rows.map((r) => {
        const s = { action: r.action, value: r.action === 'wait' ? String(r.value ?? '').trim() : storedValue(String(r.value ?? '').trim()) };
        const expect = r.action === 'wait' ? null : storedExpect(r.expect);
        if (expect) s.expect = expect;
        if (r.final) s.final = true;
        return s;
    });
}

/** Stored list → rows (friendly). */
export function toRows(list) {
    return (Array.isArray(list) ? list : []).map((s) => ({
        action: s?.action ?? 'reply',
        value: friendlyValue(s?.value ?? ''),
        expect: friendlyExpect(s?.expect ?? ''),
        final: !!s?.final,
    }));
}

/** Rows → text, one line a step. */
export function toText(rows) {
    const verb = { dial: 'dial', reply: 'press', wait: 'wait', offers: 'offers' };
    const lines = rows.map((r) => {
        let line = `${verb[r.action] ?? r.action} ${r.value}`.trimEnd();
        if (r.expect) line = line.padEnd(20) + ' > ' + r.expect;
        if (r.final) line += '  !last';
        return line;
    });
    return lines.join('\n');
}

/** Text → { rows, problems: [{ line, message }] }. */
export function fromText(text) {
    const rows = [];
    const problems = [];
    String(text ?? '').split('\n').forEach((raw, i) => {
        let line = raw.trim();
        if (line === '' || line.startsWith('//')) return;
        let final = false;
        line = line.replace(/\s*(!last|\(last\))\s*/gi, () => { final = true; return ' '; }).trim();
        const cut = line.indexOf('>');
        const left = (cut >= 0 ? line.slice(0, cut) : line).trim();
        const expect = cut >= 0 ? line.slice(cut + 1).trim() : '';
        const [word, ...rest] = left.split(/\s+/);
        const action = VERBS[(word || '').toLowerCase()];
        if (!action) {
            problems.push({ line: i + 1, message: `Line ${i + 1}: start with dial, press, offers or wait (not "${word}").` });
            return;
        }
        let value = rest.join(' ');
        // "press number" / "press PIN" mean the value, as {number} / {PIN} do.
        const bare = TOKENS.find((t) => ['number', 'amount', 'pin', 'contact'].includes(t.word.toLowerCase()) && t.word.toLowerCase() === value.toLowerCase());
        if (bare && action === 'reply') value = `{${bare.word}}`;
        const row = { action, value, expect: action === 'wait' ? '' : expect, final };
        const problem = stepProblem({ ...row }, rows.length);
        if (problem) problems.push({ line: i + 1, message: problem.replace(/^Step \d+/, `Line ${i + 1}`) });
        rows.push(row);
    });
    return { rows, problems };
}

/** "*247# → 1 → Number → Amount → PIN" */
export function flowLine(rows) {
    return rows.filter((r) => r.action !== 'wait').map((r) => r.action === 'offers' ? 'Offer list' : String(r.value || '…').replace(/\{(\w+)(\|[^}]*)?\}/g, (m, w) => {
        const t = TOKENS.find((x) => x.word.toLowerCase() === w.toLowerCase());
        return t ? t.label : w;
    })).join('  →  ');
}

export const TEMPLATES = {
    menu: { label: 'Wallet menu (cash in / send money)', rows: [
        { action: 'dial', value: '*247#', expect: '', final: false },
        { action: 'reply', value: '1', expect: '', final: false },
        { action: 'reply', value: '{number}', expect: 'amount', final: false },
        { action: 'reply', value: '{amount}', expect: 'pin', final: false },
        { action: 'reply', value: '{PIN}', expect: '', final: true },
    ] },
    oneShot: { label: 'One code (operator recharge)', rows: [
        { action: 'dial', value: '*555*{number}*{amount}*{PIN}#', expect: '', final: true },
    ] },
    offers: { label: 'Offer list (Power Load)', rows: [
        { action: 'dial', value: '*222*{number}*2#', expect: '', final: false },
        { action: 'offers', value: '', expect: 'pin', final: false },
        { action: 'reply', value: '{PIN}', expect: '', final: true },
    ] },
};

export function stepsEditor(entangled) {
    return {
        json: entangled,           // the saved JSON (Livewire)
        mode: 'builder',
        rows: [],
        text: '',
        rawJson: '',
        textProblems: [],
        jsonProblem: '',
        tokens: TOKENS,
        templates: TEMPLATES,
        help: false,
        lastOut: null,

        init() {
            this.load(this.json);
            // The form was reset / another script opened: show it.
            this.$watch('json', (v) => { if (v !== this.lastOut) this.load(v); });
        },

        load(json) {
            let list = [];
            try { list = JSON.parse(json || '[]'); } catch { list = null; }
            if (!Array.isArray(list)) {
                // Not readable (typed by hand before): open it in Advanced to fix, change nothing.
                this.rows = [];
                this.rawJson = String(json ?? '');
                this.jsonProblem = 'This JSON could not be read. Fix it here, or start again in Builder.';
                this.mode = 'json';
                return;
            }
            this.rows = toRows(list);
            this.text = toText(this.rows);
            this.rawJson = this.pretty(list);
            this.textProblems = [];
            this.jsonProblem = '';
        },

        pretty(list) {
            return JSON.stringify(list, null, 2);
        },

        /** Rows changed (Builder): save them, refresh the other views. */
        push() {
            const list = toStored(this.rows);
            this.lastOut = this.pretty(list);
            this.json = this.lastOut;
            this.rawJson = this.lastOut;
            if (this.mode !== 'text') this.text = toText(this.rows);
            this.textProblems = [];
            this.jsonProblem = '';
        },

        problems() {
            return this.rows.map((r, i) => stepProblem(r, i));
        },

        problemCount() {
            return this.problems().filter((p) => p).length + this.textProblems.length + (this.jsonProblem ? 1 : 0);
        },

        flow() {
            return flowLine(this.rows);
        },

        // ── Builder ──
        add(action = 'reply') {
            this.rows.push({ action: this.rows.length ? action : 'dial', value: '', expect: '', final: false });
            this.push();
        },
        remove(i) { this.rows.splice(i, 1); this.push(); },
        move(i, by) {
            const j = i + by;
            if (j < 0 || j >= this.rows.length) return;
            [this.rows[i], this.rows[j]] = [this.rows[j], this.rows[i]];
            this.push();
        },
        insert(i, word) {
            const r = this.rows[i];
            r.value = r.action === 'dial' || String(r.value).trim() !== '' ? `${r.value}{${word}}` : `{${word}}`;
            if (word === 'PIN' && r.action === 'reply') r.final = true;
            this.push();
        },
        setFinal(i) {
            const on = !this.rows[i].final;
            this.rows.forEach((r) => (r.final = false));
            this.rows[i].final = on;
            this.push();
        },
        useTemplate(key) {
            if (this.rows.length && !confirm('Replace the steps with this template?')) return;
            this.rows = TEMPLATES[key].rows.map((r) => ({ ...r }));
            this.push();
        },

        // ── Text / Advanced ──
        show(mode) {
            if (mode === 'text') this.text = toText(this.rows);
            if (mode === 'json') this.rawJson = this.json || '[]';
            this.mode = mode;
        },
        typedText() {
            const { rows, problems } = fromText(this.text);
            this.textProblems = problems;
            if (problems.length) return;   // the last correct steps stay
            this.rows = rows;
            const list = toStored(rows);
            this.lastOut = this.pretty(list);
            this.json = this.lastOut;
            this.rawJson = this.lastOut;
        },
        typedJson() {
            let list;
            try { list = JSON.parse(this.rawJson); } catch (e) {
                this.jsonProblem = 'Not valid JSON yet: ' + String(e.message).replace(/^JSON\.parse: /, '');
                return;
            }
            if (!Array.isArray(list)) { this.jsonProblem = 'It must be a list: [ { … }, { … } ]'; return; }
            const rows = toRows(list);
            const bad = rows.map((r, i) => stepProblem(r, i)).find((p) => p);
            if (bad) { this.jsonProblem = bad; return; }
            this.jsonProblem = '';
            this.rows = rows;
            this.lastOut = this.pretty(list);
            this.json = this.lastOut;
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('stepsEditor', stepsEditor);
});
