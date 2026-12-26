/**
 * Plain words ⇄ the patterns the system stores. Admins write "wrong pin, incorrect pin";
 * the phone (issue rules) and the server (SMS rules) read a regex. A pattern that plain
 * words cannot say stays exactly as it is ("Advanced").
 *
 * In words:  a comma = or · # = any number (amount, minutes …) · a space also fits "-" or no space (SMS).
 */

const SPECIAL = /[\\^$.*+?()[\]{}|]/g;
const NUMBER = '[\\d.,]+';
/** Not in the middle of a word: "fee" is not found in "coffee" (Bangla letters and signs too). */
const EDGE = '(?<![\\p{L}\\p{M}])';
const MAX_PHRASES = 14;

/** "wrong pin,  incorrect pin" → ["wrong pin", "incorrect pin"] */
export function phrases(words) {
    return String(words ?? '').split(/[,\n]/).map((p) => p.trim().replace(/\s+/g, ' ')).filter((p) => p !== '');
}

function phraseToRegex(phrase, gap) {
    return phrase.split(' ').map((w) => (w === '#' ? NUMBER : w.replace(SPECIAL, '\\$&'))).join(gap);
}

/** Compiled for a live try in the browser; null when it can't be read here. */
export function compile(pattern) {
    const flags = /^\(\?([is]+)\)/.exec(pattern)?.[1] ?? '';
    const body = String(pattern).replace(/^\(\?[is]+\)/, '');
    for (const f of [flags + 'u', flags]) {
        try { return new RegExp(body, f); } catch { /* next */ }
    }
    return null;
}

/** Splits at `sep` ("|" or ".*") outside every ( ) and [ ]; null = brackets don't close. */
function splitTop(body, sep) {
    const out = [];
    let depth = 0, inClass = false, from = 0;
    for (let i = 0; i < body.length; i++) {
        const c = body[i];
        if (c === '\\') { i++; continue; }
        if (inClass) { if (c === ']') inClass = false; continue; }
        if (c === '[') inClass = true;
        else if (c === '(') depth++;
        else if (c === ')') { if (--depth < 0) return null; }
        else if (depth === 0 && body.startsWith(sep, i)) { out.push(body.slice(from, i)); i += sep.length - 1; from = i + 1; }
    }
    if (depth !== 0 || inClass) return null;
    out.push(body.slice(from));
    return out;
}

/** Every phrase a simple pattern means: "(wrong|invalid)\s*pin" → [wrong pin, invalid pin]. null = not that simple. */
function expand(body, allowEdge) {
    const alternatives = splitTop(body, '|');
    if (!alternatives) return null;
    let all = [];
    for (const alt of alternatives) {
        const one = expandSequence(alt, allowEdge);
        if (!one) return null;
        all = all.concat(one);
        if (all.length > MAX_PHRASES) return null;
    }
    return all;
}

function expandSequence(text, allowEdge) {
    let results = [''];
    let i = 0;
    while (i < text.length) {
        const rest = text.slice(i);
        let options = null, m;
        if ((m = rest.match(/^(?:\\s\*-\?\\s\*|\[\\s-\]\*|\\s[*+]?)/))) options = [' '];
        else if ((m = rest.match(/^\[\\d\.,?\]\+/))) options = [' # '];
        else if ((m = rest.match(/^\\b/))) { if (!allowEdge) return null; options = ['']; }
        else if (rest[0] === '(') {
            let depth = 0, end = -1;
            for (let j = 0; j < rest.length; j++) {
                if (rest[j] === '\\') { j++; continue; }
                if (rest[j] === '(') depth++;
                if (rest[j] === ')' && --depth === 0) { end = j; break; }
            }
            if (end < 0) return null;
            const inner = rest.slice(1, end).replace(/^\?:/, '');
            if (inner.startsWith('?')) return null;
            options = expand(inner, allowEdge);
            m = [rest.slice(0, end + 1)];
        } else if ((m = rest.match(/^\\([\\^$.*+?()[\]{}|/-])/))) options = [m[1]];
        else if (!/[\\^$.*+?()[\]{}|]/.test(rest[0])) { m = [String.fromCodePoint(rest.codePointAt(0))]; options = [m[0]]; }
        if (!options) return null;
        i += m[0].length;
        if (text[i] === '?') { options = [...options, '']; i++; }
        else if (/[*+{]/.test(text[i] ?? '')) return null;
        results = results.flatMap((r) => options.map((o) => r + o));
        if (results.length > MAX_PHRASES) return null;
    }
    return results;
}

/** Phrases as the text of a field, or null (nothing left, or a comma inside one). */
function asWords(list) {
    if (!list) return null;
    const clean = [...new Set(list.map((p) => p.replace(/\s+/g, ' ').trim()))];
    return clean.length && clean.every((p) => p !== '' && !p.includes(',')) ? clean.join(', ') : null;
}

// ── Issue rules (the phone reads them: kept plain) ─────────────────

/** "wrong pin, invalid pin" → "(?i)wrong\s*pin|invalid\s*pin" */
export function wordsToMatch(words) {
    const list = phrases(words);
    return list.length ? '(?i)' + list.map((p) => phraseToRegex(p, '\\s*')).join('|') : '';
}

/** The words of a stored match, or null when only the pattern can say it. */
export function matchToWords(pattern) {
    const p = String(pattern ?? '');
    return p.startsWith('(?i)') ? asWords(expand(p.slice(4), false)) : null;
}

// ── SMS rules ──────────────────────────────────────────────────────

const group = (words) => `${EDGE}(?:${phrases(words).map((p) => phraseToRegex(p, '[\\s-]*')).join('|')})`;

/** { every, must: ["cash out", "from, received"], not: "failed" } → pattern ('' = nothing written yet) */
export function smsToPattern({ every, must, not }) {
    if (every) return '.';
    const lines = must.filter((w) => phrases(w).length);
    const without = phrases(not).length > 0;
    if (!lines.length) return '';
    if (lines.length === 1 && !without) return '(?i)' + group(lines[0]);
    return '(?i)^' + lines.map((w) => `(?=.*${group(w)})`).join('') + (without ? `(?!.*${group(not)})` : '');
}

/** A stored pattern as words, or null when only the pattern can say it. */
export function patternToSms(pattern) {
    const p = String(pattern ?? '');
    if (p === '') return { every: false, must: [''], not: '' };
    if (p === '.' || p === '.*') return { every: true, must: [''], not: '' };
    if (!p.startsWith('(?i)')) return null;
    const body = p.slice(4);

    const inGroup = (s) => (s.startsWith(EDGE + '(?:') && s.endsWith(')') ? asWords(expand(s.slice(EDGE.length + 3, -1), false)) : null);

    if (body.startsWith('^(?=.*' + EDGE)) {
        const must = [];
        let not = '';
        for (const part of body.slice(1).split(/(?=\(\?[=!]\.\*)/)) {
            const words = part.endsWith(')') ? inGroup(part.slice(5, -1)) : null;
            if (words === null) return null;
            if (part.startsWith('(?=')) must.push(words);
            else if (not === '') not = words;
            else return null;
        }
        return must.length ? { every: false, must, not } : null;
    }
    if (body.startsWith(EDGE)) {
        const words = inGroup(body);
        return words === null ? null : { every: false, must: [words], not: '' };
    }

    // Written by hand before: "cash\s*out\b.*(\bfrom\b|received)" → cash out + from, received.
    const pieces = splitTop(body, '.*');
    if (!pieces) return null;
    if (pieces.length > 1 && splitTop(body, '|').length > 1) return null;
    const must = pieces.map((s) => asWords(expand(s, true)));
    return must.every((w) => w !== null) ? { every: false, must, not: '' } : null;
}

/** One line for the lists: "cash out + from or received, but not failed". */
export function smsSummary(pattern) {
    const s = patternToSms(pattern);
    if (!s) return String(pattern ?? '');
    if (s.every) return 'every SMS';
    const or = (w) => phrases(w).join(' or ');
    return s.must.map(or).join(' + ') + (s.not ? `, but not ${or(s.not)}` : '');
}
