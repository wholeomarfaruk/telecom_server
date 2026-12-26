<?php

namespace App\Services\Transactions;

use App\Models\Transaction;

/**
 * What a phone / wallet / operator answer means, and what staff should do —
 * in Bangla, for the POS, the details drawer, the timeline and the customer panel.
 *
 * Built from the old system's answers (its status_reason per error text) and the
 * real USSD screens / SMS in its database. First match wins, so order matters:
 *   1. our own server reasons (exact English phrases this app writes),
 *   2. "the same one went already", "after the PIN", "underprocess" (the money may
 *      have gone: never tell staff to send again before they check),
 *   3. operator / wallet errors, specific before general.
 */
final class ResponseGuide
{
    /** [key, pattern, what happened, what to do] */
    protected const LIST = [
        // ── Our own reasons ─────────────────────────────────────────────
        ['retrying', 'trying\s*again\s*in',
            'নেটওয়ার্কের সমস্যা হয়েছে। ফোন কয়েক সেকেন্ড পরে নিজে থেকে আরেকবার চেষ্টা করবে (শুধু একবার)।',
            'কিছু করতে হবে না। আবারও ফেইল করলে Failed হবে, তখন চেক করে Send again দিন।'],
        ['failed_but_paid', 'marked\s*failed,\s*but',
            'ফোন Failed বলেছিল, কিন্তু ওয়ালেটের SMS বলছে টাকা গেছে।',
            'আবার পাঠাবেন না। SMS এর নাম্বার আর টাকা মিলিয়ে Successful মার্ক করুন।'],
        ['same_running', 'same\s*number\s*and\s*amount\s*is\s*still\s*running',
            'একই নাম্বারে একই টাকার আরেকটা লেনদেন এখন চলছে।',
            'কিছু করতে হবে না। আগেরটা শেষ হলে এটা নিজে থেকে যাবে।'],
        ['not_dialed', 'not\s*dialed',
            'ফোন এটা ডায়াল করেনি, তাই টাকা যায়নি।',
            'এখনো দরকার হলে Send again দিন।'],
        ['ussd_stuck', 'stopped\s*answering.*before\s*the\s*PIN',
            'USSD মাঝপথে আটকে গিয়েছিল। দুইবার চেষ্টা করেও হয়নি। PIN দেওয়া হয়নি, তাই টাকা যায়নি।',
            'ফোনের নেটওয়ার্ক দেখুন, তারপর Send again দিন।'],
        ['ussd_stuck_after', 'stopped\s*answering',
            'PIN দেওয়ার পরে USSD আটকে গেছে, তাই টাকা চলে যেতেও পারে। এটা নিজে থেকে আর পাঠানো হবে না।',
            'SMS এর জন্য অপেক্ষা করুন বা ওয়ালেট দেখুন। টাকা গেলে Successful, না গেলে Send again দিন।'],
        ['ask_staff', 'asks\s*staff|choose\s*an\s*option',
            'রিচার্জের বদলে ফোনে একটা লিস্ট (অফার) এসেছে। ফোন অপেক্ষা করছে।',
            'পপআপে কাস্টমারের অপশনটা বেছে দিন। ফোন নিজে থেকে সেটা চাপবে।'],
        ['no_option', 'no\s*option\s*was\s*chosen|needs\s*staff\s*input|from\s*staff\s*in\s*time|staff\s*chose\s*nothing|list\s*closed\s*before',
            'ফোনে অফারের লিস্ট এসেছিল, কিন্তু সময়ের মধ্যে কোনো অপশন দেওয়া হয়নি।',
            'ওয়ালেটে দেখুন টাকা গেছে কিনা। না গেলে Send again দিন, সেখানে অপশনটা বেছে দিতে পারবেন।'],
        ['phone_lost', 'phone\s*lost\s*connection',
            'লেনদেন চলার সময় ফোনের ইন্টারনেট কানেকশন কেটে গেছে।',
            'ওয়ালেটে দেখুন টাকা গেছে কিনা (SMS বা ব্যালেন্স)। গেলে Successful মার্ক করুন, না গেলে Send again দিন। ফোন ফিরে এসে রিপোর্ট দিলে নিজে থেকেই ঠিক হয়ে যাবে।'],
        ['no_record', 'no\s*record\s*of',
            'ফোনে এই কাজের কোনো রেকর্ড নেই (অ্যাপ রিসেট বা নতুন করে ইনস্টল হয়েছে)।',
            'ওয়ালেটে দেখুন টাকা গেছে কিনা। গেলে Successful মার্ক করুন, না গেলে Send again দিন।'],
        ['not_confirmed', 'did\s*not\s*confirm',
            'ফোন কাজটা পেয়েছে কিনা জানায়নি।',
            'ফোন চালু আর অনলাইন আছে কিনা দেখুন। ওয়ালেটে চেক করে Successful / Failed মার্ক করুন, অথবা Send again দিন।'],
        ['not_reached', 'phone\s*not\s*reached',
            'কাজটা এখনো ফোনে পৌঁছায়নি।',
            'ফোনের ইন্টারনেট দেখুন। পৌঁছালে নিজে থেকেই চলবে।'],
        ['no_sms', 'no\s*confirmation\s*SMS',
            'সময়ের মধ্যে কনফার্মেশন SMS আসেনি।',
            'ওয়ালেটে চেক করুন (ব্যালেন্স বা স্টেটমেন্ট), তারপর Successful বা Failed মার্ক করুন।'],
        ['no_result', 'too\s*long\s*without|gave\s*no\s*result|did\s*not\s*answer',
            'ফোন সময়মতো কোনো ফলাফল দেয়নি।',
            'ফোন আর ওয়ালেট চেক করুন। টাকা গেলে Successful মার্ক করুন, না গেলে Send again দিন।'],
        ['no_ready_sim', 'waiting\s*for\s*(a\s*ready|the\s*chosen)',
            'এখন কোনো ফোন বা সিম রেডি নেই। হয়তো ফোন কানেক্টেড না, সিমে ব্যালেন্স কম, অথবা লিমিট শেষ।',
            'ফোন অনলাইন করুন বা সিমে ব্যালেন্স দিন, অথবা Edit করে অন্য সিম বেছে নিন। রেডি হলে নিজে থেকে চলে যাবে।'],
        ['no_clear', 'no\s*clear\s*success|waiting\s*for\s*the\s*wallet\s*SMS',
            'USSD-তে পরিষ্কার "সফল" লেখা আসেনি, তাই SMS এর অপেক্ষায় আছে।',
            'কিছু করতে হবে না। SMS এলে নিজে থেকে Successful হবে, না এলে Check এ যাবে।'],
        ['access_off', 'USSD\s*access\s*is\s*off',
            'ফোনে USSD অ্যাক্সেস বন্ধ আছে।',
            'ফোনে Settings → Accessibility → Telecom Server চালু করুন, তারপর Send again দিন।'],
        ['needs_staff', 'needs\s*staff\s*input',
            'USSD এমন কিছু জানতে চাইছে যেটা স্টাফকে দেখে দিতে হবে (যেমন প্যাক বা অপশন বাছাই)।',
            'নিচে স্ক্রিনের লেখা পড়ুন। ওয়ালেটে করে Done on the app দিন, অথবা চেক করে Send again দিন।'],
        ['app_error', 'App\s*error|Couldn.t\s*(type|press)',
            'ফোনের অ্যাপে সমস্যা হয়েছে।',
            'ফোন চেক করুন। ওয়ালেটে দেখে Successful / Failed মার্ক করুন, অথবা Send again দিন।'],

        // ── The money may have gone ─────────────────────────────────────
        ['duplicate', 'duplicate|within\s*[\d.]+\s*min|same\s*recharge\s*service|same\s*as\s*current\s*requested|try\s*(again\s*)?after\s*[\d.]+\s*min|may\s*have\s*gone\s*already',
            'একই নাম্বারে একই টাকা একটু আগেই পাঠানো হয়েছে। তাই অপারেটর এটাকে ডুপ্লিকেট (রিপিট) বলছে।',
            'আগেরটা সম্ভবত চলে গেছে, আবার পাঠাবেন না। SMS এর জন্য অপেক্ষা করুন বা ওয়ালেটের ব্যালেন্স দেখুন। সত্যিই না গেলে ২-৫ মিনিট পর Send again দিন।'],
        ['refund', 'credited\s*back|refund|revers(ed|al)',
            'অপারেটর টাকা ফেরত দিয়েছে, মানে রিচার্জ হয়নি।',
            'ওয়ালেটে চেক করে Failed মার্ক করুন। গ্রাহককে আবার দিতে হলে Send again দিন।'],
        ['after_pin', 'after\s*the\s*PIN',
            'PIN দেওয়ার পরে উত্তর পরিষ্কার বোঝা যায়নি, তাই টাকা চলে যেতেও পারে।',
            'আগে ওয়ালেটের SMS বা ব্যালেন্স দেখুন। টাকা গেলে Successful, না গেলে Failed মার্ক করুন। চেক না করে আবার পাঠাবেন না।'],

        ['underprocess', 'underprocess|sent\s*for\s*processing|will\s*(get|be)\s*(notified|confirm)|request\s*received|confirmation\s*message',
            'অপারেটর রিকোয়েস্ট নিয়েছে, এখন কনফার্মেশন SMS এর অপেক্ষায়।',
            'কিছু করতে হবে না। SMS এলে নিজে থেকে Successful হবে।'],

        // ── Wallet / operator answers ───────────────────────────────────
        ['pin', '(wrong|incorrect|invalid)\s*(menu\s*)?pin|pin.*(blocked|locked)|(blocked|locked).*pin|without\s*the\s*PIN',
            'এজেন্ট সিমের PIN ভুল, অথবা PIN লক হয়ে গেছে।',
            'অ্যাডমিন: ওয়ালেটের হেল্পলাইনে কল করে PIN ঠিক করুন (বিকাশ ১৬২৪৭)। তারপর সিস্টেমে সিমের নতুন PIN দিন, না দিলে আবার লক হবে। এরপর Send again দিন।'],
        ['wrong_sim', 'to\s*open\s*\w*\s*Account|not\s*registered\s*(as\s*)?(an\s*)?agent',
            'ফোনের এই স্লটে সঠিক এজেন্ট সিম নেই।',
            'অ্যাডমিন: ফোনে ঠিক সিম লাগানো আছে কিনা দেখুন, অথবা ডিভাইসে সিম স্লট ঠিক করুন। তারপর Send again দিন।'],
        ['not_personal', 'feature\s*is\s*not\s*supported|invalid\s*account\s*type',
            'এই নাম্বারটি পার্সোনাল একাউন্ট না (এজেন্ট বা মার্চেন্ট)। এজেন্ট থেকে শুধু পার্সোনাল নাম্বারে ক্যাশ ইন করা যায়।',
            'গ্রাহককে একটি পার্সোনাল নাম্বার দিতে বলুন। নাম্বার Edit করে আবার পাঠান।'],
        ['no_account', 'invalid\s*\w*\s*account\s*no|not\s*have\s*a\s*registered|account\s*does\s*not\s*exist|invalid\s*(or\s*inactive\s*)?account\s*number|number.{0,20}is\s*not\s*valid',
            'এই নাম্বারে কোনো একাউন্ট খোলা নেই, অথবা নাম্বারটি ভুল।',
            'গ্রাহকের সাথে নাম্বারটা আবার মিলিয়ে নিন। ঠিক নাম্বার দিয়ে Edit করে আবার পাঠান।'],
        ['wrong_operator', 'subscriber\s*number\s*not\s*found|un-?supported\s*network',
            'নাম্বারটি এই অপারেটরের না, অথবা নাম্বারটি ভুল।',
            'অপারেটর ঠিক আছে কিনা দেখুন (GP / Robi / Airtel / Banglalink / Teletalk)। ঠিক করে Edit করে আবার পাঠান।'],
        ['restricted', 'restricted\s*number',
            'অপারেটর এই নাম্বারে রিচার্জ নিচ্ছে না (নাম্বারটি restricted)।',
            'গ্রাহককে অন্য একটি নাম্বার দিতে বলুন।'],
        ['closed', 'not\s*active|state\s*which\s*prohibits|restricted\s*and\s*needs|update\s*KYC|account\s*is\s*(blocked|locked|suspended)',
            'গ্রাহকের একাউন্টটি বন্ধ বা লক করা আছে (অথবা KYC আপডেট করতে হবে)।',
            'নাম্বারটা আবার মিলিয়ে নিন। নাম্বার ঠিক থাকলে গ্রাহককে একটি সচল নাম্বার দিতে বলুন।'],
        ['per_tx_limit', 'per\s*transaction\s*maximum|maximum\s*amount\s*per',
            'এক লেনদেনে এত টাকা পাঠানো যায় না।',
            'টাকা ভাগ করে কয়েকবারে পাঠান।'],
        ['customer_limit', 'payee\s*(transaction\s*)?limit|not\s*within\s*limit|monthly|daily\s*(total|usage)|limit\s*exceed',
            'গ্রাহকের একাউন্টের দৈনিক বা মাসিক লিমিট শেষ।',
            'কম টাকা পাঠান, অথবা গ্রাহককে অন্য নাম্বার দিতে বলুন, অথবা পরে চেষ্টা করুন।'],
        ['low_amount', 'amount\s*too\s*low|minimum\s*amount|less\s*than\s*(the\s*)?minimum',
            'টাকার পরিমাণ খুব কম, এই সার্ভিসের সর্বনিম্ন সীমার নিচে।',
            'বেশি টাকা দিয়ে আবার পাঠান।'],
        ['our_balance', 'insufficient|not\s*have\s*enough\s*(credit|balance)|low\s*balance',
            'আমাদের সিমে যথেষ্ট ব্যালেন্স নেই।',
            'সিমে ব্যালেন্স লোড করুন, অথবা Edit করে অন্য সিম বেছে নিন। তারপর Send again দিন।'],
        ['policy', 'policy\s*does\s*not\s*allow|not\s*allowed',
            'ওয়ালেটের নিয়মে এই লেনদেন করা যায় না।',
            'অন্য নাম্বার বা অন্য সার্ভিস দিয়ে চেষ্টা করুন।'],
        ['network', 'connection\s*problem|invalid\s*mmi|network|ussd\s*(error|fail)|dial\s*failed|no\s*ussd\s*answer',
            'নেটওয়ার্কের সমস্যার কারণে ফোন USSD চালাতে পারেনি।',
            'PIN দেওয়ার আগেই থেমে গেছে, তাই টাকা যায়নি। ফোনের নেটওয়ার্ক আর সিম দেখুন, তারপর Send again দিন।'],
        ['service_down', 'not\s*available|unavailable|try\s*(again\s*)?later|cannot\s*be\s*processed\s*at\s*this\s*time|temp\s*error|something\s*went\s*wrong|unable\s*to\s*process|request\s*not\s*processed|try\s*after',
            'অপারেটর বা ওয়ালেটের সার্ভিসে এখন সাময়িক সমস্যা চলছে।',
            'কয়েক মিনিট পরে ওয়ালেটে চেক করুন, তারপর Send again দিন।'],
        ['menu', 'menu\s*number\s*is\s*incorrect|invalid\s*(input|option|menu)|unexpected\s*ussd\s*screen|not\s*on\s*the\s*screen|menu\s*ended\s*early|too\s*many\s*ussd\s*screens|can.t\s*run\s*inside|regex|no\s*ussd\s*code',
            'USSD মেনু মেলেনি। হয়তো অপারেটর মেনু বদলেছে, অথবা স্ক্রিপ্টে ভুল আছে।',
            'অ্যাডমিন: Services থেকে এই অ্যাকশনের USSD স্ক্রিপ্ট চেক করুন। ওয়ালেটে চেক করে Send again দিন।'],
        ['ad_screen', 'offer|internet\s*session|mygp|dial\s*korun',
            'USSD মেনুর বদলে অপারেটরের অফার বা বিজ্ঞাপনের মেসেজ এসেছে।',
            'ওয়ালেটে চেক করে Send again দিন।'],
        ['recharge_failed', 'recharge\s*failed|transaction\s*failed',
            'রিচার্জ হয়নি। অপারেটর কোনো কারণ বলেনি।',
            'নাম্বার আর অপারেটর মিলিয়ে দেখুন, তারপর Send again দিন।'],
    ];

    /** Nothing matched: by status. */
    protected const FALLBACK = [
        Transaction::FAILED => ['failed', 'ফেইল হয়েছে, কিন্তু কারণটা সিস্টেম চিনতে পারেনি।',
            'নিচে ফোনের উত্তর পড়ুন। ওয়ালেটে চেক করুন, তারপর দরকার হলে Send again দিন।'],
        Transaction::REVIEW => ['review', 'টাকা গেছে কিনা নিশ্চিত না।',
            'ওয়ালেটে চেক করুন (SMS বা ব্যালেন্স)। টাকা গেলে Successful মার্ক করুন, না গেলে Send again দিন।'],
    ];

    /** Statuses where a request still needs (or may need) someone. */
    protected const ACTIVE = [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW, Transaction::FAILED];

    /**
     * The whole guide, in order (first match wins), for the wallet page.
     *
     * @return list<array{key: string, pattern: string, what: string, todo: string}>
     */
    public static function entries(): array
    {
        return array_map(fn (array $e) => ['key' => $e[0], 'pattern' => $e[1], 'what' => $e[2], 'todo' => $e[3]], self::LIST);
    }

    /**
     * The first entry that fits any of the texts.
     *
     * @return array{key: string, what: string, todo: string}|null
     */
    public static function match(?string ...$texts): ?array
    {
        $text = trim(implode("\n", array_filter($texts, fn ($t) => is_string($t) && $t !== '')));
        if ($text === '') {
            return null;
        }

        foreach (self::LIST as [$key, $pattern, $what, $todo]) {
            if (preg_match('~' . $pattern . '~iu', $text)) {
                return ['key' => $key, 'what' => $what, 'todo' => $todo];
            }
        }

        return null;
    }

    /**
     * For a status: a match, else the status's own line (failed / check).
     *
     * @return array{key: string, what: string, todo: string}|null
     */
    public static function explain(?string $status, ?string ...$texts): ?array
    {
        if ($hit = self::match(...$texts)) {
            return $hit;
        }
        if ($status !== null && isset(self::FALLBACK[$status])) {
            [$key, $what, $todo] = self::FALLBACK[$status];

            return ['key' => $key, 'what' => $what, 'todo' => $todo];
        }

        return null;
    }

    /**
     * What to show on a transaction now. Open requests: from its reason and the
     * phone's answer. Finished ones: only when flagged (e.g. the operator refunded it).
     *
     * @return array{key: string, what: string, todo: string}|null
     */
    public static function forTransaction(Transaction $tx): ?array
    {
        if (! in_array($tx->status, self::ACTIVE, true) || $tx->kind !== 'request') {
            return $tx->flag_reason ? self::match($tx->flag_reason) : null;
        }

        return self::explain($tx->status, $tx->status_reason, $tx->response, $tx->flag_reason);
    }

    /** Reasons that are about the customer's number / account: the customer panel shows these. */
    protected const CUSTOMER_KEYS = ['not_personal', 'no_account', 'wrong_operator', 'restricted', 'closed', 'per_tx_limit', 'customer_limit', 'low_amount', 'policy'];

    /** For the customer panel: why a failed request failed, when it is about their number. */
    public static function forCustomer(Transaction $tx): ?string
    {
        if ($tx->status !== Transaction::FAILED) {
            return null;
        }
        $hit = self::match($tx->status_reason, $tx->response);

        return $hit && in_array($hit['key'], self::CUSTOMER_KEYS, true) ? $hit['what'] : null;
    }
}
