<?php

namespace App\Services\Transactions;

use App\Models\AgentSimService;
use App\Models\PhoneSms;
use App\Models\Service;
use App\Models\SmsRule;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Throwable;

/**
 * A wallet SMS just arrived on one of our SIMs (IncomingSms → here):
 *
 *  1. which wallet(s)? The SMS sender ("bKash", "NAGAD", "16216" …) is
 *     matched against each wallet's "SMS sender" setting.
 *  2. the account's balance is updated from "Balance Tk …".
 *  3. the wallet's SMS rules are checked in its order and the first match
 *     decides (Admin → Wallets → SMS rules; a rule can be shared by wallets,
 *     it then acts for the wallet whose list it matched in):
 *       money_in → a new unsettled entry tagged with the rule (bkacr …),
 *                  only on a SIM holding this wallet unless the rule says otherwise
 *       confirm  → confirms the matching request: same wallet, same amount,
 *                  same customer number (when the SMS has one), still waiting;
 *                  limited to the rule's service when it has one
 *       refund   → the operator gave our money back: that request failed.
 *                  It goes to Check (same TrxID, else same amount + number);
 *                  one already successful keeps its status but is flagged
 *       balance  → nothing more
 *       ignore   → nothing more
 *  4. the SMS remembers the rule and what happened (outcome), for the inbox.
 *
 * SmsGuard runs first: a sender that only looks like a wallet's ("BKASH",
 * a personal number with bKash-style text …) is "spoof" and nothing is done;
 * a money SMS whose balance doesn't add up is "suspicious": its cash out
 * waits for a staff check, it confirms no request, and it doesn't overwrite
 * our balance.
 */
class SmsTransactions
{
    public const OUTCOMES = [
        'money_in' => 'Money in entry',
        'confirmed' => 'Confirmed a request',
        'refunded' => 'Refunded — request sent to Check',
        'balance' => 'Balance only',
        'ignored' => 'Ignored by rule',
        'duplicate' => 'Already caught',
        'no_account' => 'SIM has no account',
        'no_match' => 'No waiting request',
        'unreadable' => 'Amount not found',
        'no_rule' => 'No rule matched',
        'spoof' => 'Fake sender — blocked',
        'suspicious' => 'Doesn\'t add up — not confirmed',
        'own_transfer' => 'From our own SIM',
    ];

    /** Outcomes / flags staff must look at. */
    public const ATTENTION = ['no_match', 'unreadable', 'no_rule', 'no_account', 'spoof', 'suspicious'];

    /** Why the SMS being processed is doubtful (set by apply()). */
    protected ?string $flagReason = null;

    /**
     * A late SMS: the wallet reported a newer balance since its time (a balance check,
     * a later SMS). Its balance is history: not checked against ours, never taken; its
     * money goes into the gap that newer balance showed.
     */
    protected bool $late = false;

    /** Its balance didn't add up: the figures, for the phone's balance check (BalanceChecks). */
    protected ?array $gap = null;

    public function __construct(
        protected WalletSmsParser $parser,
        protected TransactionService $transactions,
        protected SmsGuard $guard,
    ) {
    }

    /** @return string one of OUTCOMES' keys, or 'not_wallet' */
    public function process(PhoneSms $sms): string
    {
        $wallets = $this->walletsFor($sms->sender);   // "8383" = Robi and Airtel
        if ($wallets->isEmpty()) {
            $reason = $this->guard->spoofReason($sms->sender, $sms->body, $this->walletsWithSender());
            if ($reason === null) {
                return 'not_wallet';
            }

            $sms->forceFill(['outcome' => 'spoof', 'flag' => 'spoof', 'flag_reason' => mb_substr($reason, 0, 500)])->saveQuietly();
            $this->alert("Fake wallet SMS blocked: {$reason}");

            return 'spoof';
        }

        $this->flagReason = null;
        $this->gap = null;
        $this->late = false;
        [$rule, $ruleWallet] = $this->ruleFor($wallets, $sms->body) ?? [null, null];
        $outcome = $this->apply($sms, $wallets, $rule, $ruleWallet);

        $sms->forceFill([
            'sms_rule_id' => $rule?->id,
            'outcome' => $outcome,
            'flag' => $this->flagReason ? 'suspicious' : null,
            'flag_reason' => $this->flagReason ? mb_substr($this->flagReason, 0, 500) : null,
        ])->saveQuietly();

        if ($this->flagReason) {
            $this->alert(($outcome === 'money_in' ? 'Check this cash out before paying: ' : 'Wallet SMS not trusted: ') . $this->flagReason);
        }

        // Didn't add up — usually something done on the wallet app (no SMS): the phone asks the wallet its real balance.
        if ($this->gap && $this->flagReason === $this->gap['problem'] && $outcome !== 'duplicate') {
            app(BalanceChecks::class)->afterGap($sms, $this->gap);
        }

        return $outcome;
    }

    /**
     * When the wallet did it: the time in the SMS ("20/12/2026 21:30") when it is
     * believable (within a day before the phone got it), else when the phone got it.
     */
    protected function walletTime(PhoneSms $sms): ?\Carbon\CarbonInterface
    {
        $got = $sms->received_at;
        $said = ScreenshotReader::timeOf($sms->body);
        $said = $said ? \Illuminate\Support\Carbon::parse($said, site_timezone()) : null;
        if ($said && $got && $said->betweenIncluded($got->copy()->subDay(), $got->copy()->addMinutes(5))) {
            return $said;
        }

        return $got;
    }

    /**
     * SmsGuard's balance check. A wallet app's own notification may carry no
     * balance: that alone is no reason to doubt it (only the app can post it).
     */
    protected function balanceProblem(PhoneSms $sms, ?AgentSimService $account, ?float $before, ?float $after, float $amount, string $direction): ?string
    {
        if (($after === null && $sms->source === 'app') || $this->late) {
            return null;
        }
        $problem = $this->guard->balanceProblem($before, $after, $amount, $direction);
        if ($problem && $account && $before !== null && $after !== null && $this->gap === null) {
            $this->gap = ['problem' => $problem, 'account' => $account, 'before' => $before, 'after' => $after, 'amount' => $amount, 'direction' => $direction];
        }

        return $problem;
    }

    /**
     * What would happen to this text, without saving anything — for the
     * "Test an SMS" box on the wallet page.
     *
     * @return array{rule: ?SmsRule, parsed: ?array, does: string}
     */
    public function preview(Service $wallet, string $body): array
    {
        $rule = $this->ruleFor(collect([$wallet]), $body)[0] ?? null;

        return [
            'rule' => $rule,
            'parsed' => $this->parser->parse($body),
            'does' => $rule ? $rule->doesLabel() : 'Nothing — no rule matched (balance is still read)',
        ];
    }

    protected function apply(PhoneSms $sms, Collection $wallets, ?SmsRule $rule, ?Service $ruleWallet): string
    {
        $parsed = $this->parser->parse($sms->body);
        // A money figure to act on (a balance-only SMS just updates the balance).
        $readable = $parsed !== null && $parsed['amount'] !== null;

        // The account on this SIM — of the wallet whose rule matched.
        $account = $this->accountFor($ruleWallet ? collect([$ruleWallet]) : $wallets, $sms);

        // Balance just before this SMS: commission has no SMS of its own,
        // it is the part of the balance change the amount doesn't explain.
        $before = $account?->balance !== null ? (float) $account->balance : null;
        $at = $this->walletTime($sms);
        $this->late = $account !== null && $at !== null && $account->balance_updated_at !== null
            && in_array($account->balance_source, AgentSimService::WALLET_SOURCES, true)
            && $at->copy()->addMinutes(5)->lte($account->balance_updated_at);   // 5 min: phone clocks and minute-only SMS times
        if ($this->late) {
            $before = null;   // its balance before isn't ours now
        }
        if ($parsed) {
            $parsed['balance_before'] = $before;
            $parsed['late'] = $this->late;
        }

        // Money from one of our own SIMs (balance moved between our accounts): not a cash out.
        $from = $rule?->does === SmsRule::MONEY_IN && $readable ? $this->ownAccount($parsed['number'] ?? null, $ruleWallet, $account) : null;

        // Money in: the balance must add up and the SMS centre be a usual one
        // (a confirm is checked in confirm(), once we know it pays a request).
        if ($rule?->does === SmsRule::MONEY_IN && $readable && $account && ! $from) {
            // Staff already added it by hand (and our balance with it): the SMS balance is the one we have.
            $handMade = $this->transactions->manualMatch($account, $ruleWallet->id, $parsed);
            // (only a commission may still come on top: the amount itself is in already)
            $problem = $this->balanceProblem($sms, $account, $before, $parsed['balance'], (float) $parsed['amount'], '+');
            if ($problem && $handMade && $this->balanceProblem($sms, null, $before, $parsed['balance'], 0.0, '+') === null) {
                $problem = null;
            }
            $this->flagReason = $problem ?? $this->guard->smscProblem($account, $sms->smsc);
        }

        $outcome = $from
            ? $this->ownTransfer($sms, $parsed, $from, $account, $rule, $ruleWallet)
            : $this->decide($sms, $parsed, $rule, $ruleWallet, $wallets, $account);

        // Seen before (same TrxID): nothing new — not its balance either, it is old.
        if ($outcome === 'duplicate') {
            $this->flagReason = null;

            return $outcome;
        }

        // A doubtful SMS never overwrites the balance we trust; a late one never takes it back.
        if ($parsed && $parsed['balance'] !== null && $account && ! $this->flagReason && ! $this->late) {
            $account->setBalance($parsed['balance'], 'sms', $sms->received_at);
        }
        // Late money: part of the gap the newer balance showed (time-wise), not a new balance move.
        if ($this->late && $readable && in_array($outcome, ['money_in', 'confirmed'], true)) {
            $dir = $outcome === 'money_in' ? '+' : '-';
            $moved = (float) $parsed['amount'] + ($dir === '-' ? (float) ($parsed['fee'] ?? 0) : 0.0);
            $checks = app(BalanceChecks::class);
            if ($gap = $checks->gapFor($account, $dir, $moved, $at) ?? $checks->gapFor($account, $dir, (float) $parsed['amount'], $at)) {
                $checks->cover($gap, $moved, 'SMS ' . local_time($at)?->format('d M h:i A') . ' ৳' . number_format((float) $parsed['amount'], 2));
            }
        }
        if (in_array($outcome, ['money_in', 'confirmed'], true) && ! $this->flagReason) {
            $this->guard->learnSmsc($account, $sms->smsc);
        }

        return $outcome;
    }

    protected function decide(PhoneSms $sms, ?array $parsed, ?SmsRule $rule, ?Service $ruleWallet, Collection $wallets, ?AgentSimService $account): string
    {
        if (! $rule) {
            return 'no_rule';
        }

        switch ($rule->does) {
            case SmsRule::IGNORE:
                return 'ignored';

            case SmsRule::BALANCE:
                return 'balance';

            case SmsRule::MONEY_IN:
                if (! $parsed || $parsed['amount'] === null) {
                    return 'unreadable';
                }
                if ($rule->needs_account && ! $account) {
                    return 'no_account';
                }

                return $this->transactions->createCashOut($parsed, $account, $ruleWallet->id, $sms->id, $sms->body, $rule, $this->flagReason) ? 'money_in' : 'duplicate';

            case SmsRule::CONFIRM:
                if (! $parsed || $parsed['amount'] === null) {
                    return 'unreadable';
                }

                return $this->confirm($sms, $parsed, $rule, $wallets, $account);

            case SmsRule::REFUND:
                if (! $parsed || $parsed['amount'] === null) {
                    return 'unreadable';
                }

                return $this->refund($parsed, $rule, $wallets, $sms);
        }

        return 'no_rule';
    }

    /** Any wallet with this sender: "8383" is both Robi and Airtel. */
    protected function confirm(PhoneSms $sms, array $parsed, SmsRule $rule, Collection $wallets, ?AgentSimService $account): string
    {
        $candidates = Transaction::query()
            ->where('kind', Transaction::KIND_REQUEST)
            ->whereIn('status', [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW])
            ->whereIn('service_id', $wallets->pluck('id'))
            ->when($rule->product_id, fn ($q) => $q->where('product_id', $rule->product_id))
            ->where('amount', $parsed['amount'])
            ->where('created_at', '>=', now()->subHours(6))
            ->where(fn ($q) => $q->whereNull('agent_device_id')->orWhere('agent_device_id', $sms->agent_device_id))
            ->orderBy('id')
            ->get();

        if (WalletSmsParser::numberFits($parsed, null) !== null) {
            // Its number, in full or hidden ("016****2495", "0173XXXX903").
            $match = $candidates->first(fn (Transaction $t) => WalletSmsParser::numberFits($parsed, $t->customer_number) === true);
        } else {
            // No number in the SMS (bill payments): only when it can't be anything else.
            $match = $candidates->count() === 1 ? $candidates->first() : null;
        }

        // Refused as a repeat ("Possible duplicate request", "… within 3 minutes …"): this SMS is
        // most likely the earlier one's. A finished one that has no SMS yet takes it first, so the
        // same money is never counted twice; else it confirms this one (the same request sent again).
        // The same when this one was not dialed yet, or the finished one has this very TrxID. Else it is
        // this one's: a wrong guess would leave a paid request waiting, and staff would send it again.
        if ($match) {
            $done = $this->doneMatch($sms, $parsed, $rule, $wallets);
            $sameTrx = $done && $done->trx_id !== null && strcasecmp($done->trx_id, (string) ($parsed['trx_id'] ?? '')) === 0;
            if ($done && $done->id !== $match->id && ($sameTrx || $match->isDuplicateNotice() || $this->transactions->notDialed($match))) {
                $this->transactions->attachSmsToDone($done, $parsed, $sms->id, $sms->body, $rule->id);
                $this->transactions->addNote($match, "The wallet SMS went to the earlier one ({$done->reference}): this repeat still waits", [
                    'sms' => mb_substr($sms->body, 0, 2000), 'sms_id' => $sms->id,
                ]);

                return 'confirmed';
            }
        }

        if (! $match) {
            // The phone's USSD result may have finished it already: link the SMS to it.
            if ($done = $this->doneMatch($sms, $parsed, $rule, $wallets)) {
                $this->transactions->attachSmsToDone($done, $parsed, $sms->id, $sms->body, $rule->id);

                return 'confirmed';
            }

            return $this->failedMatch($sms, $parsed, $rule, $wallets, $account) ? 'confirmed' : 'no_match';
        }

        // It pays one of our requests: its balance must add up too. The phone may
        // have reported this very balance already (job result) — that's fine.
        if ($account) {
            $current = $account->fresh()->balance;
            $already = $current !== null && $parsed['balance'] !== null && abs((float) $current - (float) $parsed['balance']) < 0.01
                && $match->agent_sim_service_id === $account->id;
            $this->flagReason = ($already ? null : $this->balanceProblem($sms, $account, $parsed['balance_before'], $parsed['balance'], (float) $parsed['amount'], '-'))
                ?? $this->guard->smscProblem($account, $sms->smsc);
            if ($this->flagReason) {
                return 'suspicious';   // the request keeps waiting; staff resolve it
            }
        }

        try {
            // The balance before only counts when the SMS is from the account that did the job.
            $before = $account && $match->agent_sim_service_id === $account->id ? $parsed['balance_before'] : null;
            $this->transactions->confirmFromSms($match, $parsed, $sms->id, $sms->body, $rule->id, $before);

            return 'confirmed';
        } catch (TransactionException) {
            return 'no_match';   // it moved on meanwhile
        }
    }

    /** The phone said "failed", but this SMS says that very request went: back to Check. */
    protected function failedMatch(PhoneSms $sms, array $parsed, SmsRule $rule, Collection $wallets, ?AgentSimService $account): bool
    {
        if (WalletSmsParser::numberFits($parsed, null) === null) {
            return false;
        }
        $failed = Transaction::query()
            ->where('kind', Transaction::KIND_REQUEST)->where('status', Transaction::FAILED)
            ->whereNotNull('job_msg_id')->whereNull('phone_sms_id')
            ->whereIn('service_id', $wallets->pluck('id'))
            ->when($rule->product_id, fn ($q) => $q->where('product_id', $rule->product_id))
            ->where('agent_device_id', $sms->agent_device_id)
            ->where('amount', $parsed['amount'])
            ->where('completed_at', '>=', now()->subHour())
            ->get()->filter(fn (Transaction $t) => WalletSmsParser::numberFits($parsed, $t->customer_number) === true);
        if ($failed->count() !== 1) {
            return false;   // two alike: don't guess
        }
        if ($account && ($this->flagReason = $this->guard->smscProblem($account, $sms->smsc))) {
            return false;
        }

        try {
            $this->transactions->failedButPaid($failed->first(), $parsed, $sms->id, $sms->body);

            return true;
        } catch (TransactionException) {
            return false;
        }
    }

    /**
     * The operator refunded one of our requests ("credited back for failed
     * transaction number R…"): it failed. Found by its TrxID, else by amount +
     * number when only one fits (last 24 hours). Never marked failed here —
     * staff check it, because the customer may already have been charged.
     */
    protected function refund(array $parsed, SmsRule $rule, Collection $wallets, PhoneSms $sms): string
    {
        $requests = Transaction::query()
            ->where('kind', Transaction::KIND_REQUEST)
            ->whereIn('status', [Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW, Transaction::SUCCESSFUL])
            ->whereIn('service_id', $wallets->pluck('id'))
            ->where('created_at', '>=', now()->subDay())
            ->orderByDesc('id')
            ->get();

        $trx = $parsed['trx_id'] ?? null;
        $match = $trx ? $requests->first(fn (Transaction $t) => $t->trx_id !== null && strcasecmp($t->trx_id, $trx) === 0) : null;
        if (! $match) {
            // A different TrxID on our row means it is another payment.
            $same = $requests->filter(fn (Transaction $t) => ($t->trx_id === null || ! $trx)
                && abs((float) $t->amount - (float) $parsed['amount']) < 0.01
                && WalletSmsParser::numberFits($parsed, $t->customer_number) === true);
            $match = $same->count() === 1 ? $same->first() : null;   // two alike: don't guess
        }
        if (! $match) {
            return 'no_match';
        }

        $this->transactions->refundedBySms($match, $parsed, $sms->body);
        $this->alert("Operator refunded {$match->reference} (৳" . number_format((float) $match->amount, 2) . " to {$match->customer_number}): the recharge failed. Check it and mark it failed.");

        return 'refunded';
    }

    /**
     * Money from one of our own SIMs: staff moved balance between our accounts
     * (send money from SIM A to SIM B). It is recorded as money in, settled at
     * once with no cash given: nobody is paid for it and the drawer doesn't move.
     * When our own send money for it is found (TrxID, else amount + both
     * numbers) the SMS is proven and its balance is the real one; without it,
     * a balance that doesn't add up is still not trusted.
     */
    protected function ownTransfer(PhoneSms $sms, array $parsed, AgentSimService $from, ?AgentSimService $to, SmsRule $rule, Service $wallet): string
    {
        $seen = PhoneSms::where('outcome', 'own_transfer')->whereKeyNot($sms->id)
            ->where('agent_device_id', $sms->agent_device_id)->where('body', $sms->body)->exists();
        if ($seen) {
            return 'duplicate';
        }

        $sent = $this->ownSend($parsed, $from, $to);
        $this->flagReason = $sent || ! $to ? null
            : $this->balanceProblem($sms, $to, $parsed['balance_before'] ?? null, $parsed['balance'], (float) $parsed['amount'], '+');

        if (! $this->transactions->createOwnTransferIn($parsed, $to, $wallet->id, $sms->id, $sms->body, $rule, $from, $this->flagReason)) {
            return 'duplicate';
        }
        if ($sent) {
            $this->transactions->noteReceivedOnOwnSim($sent, $to, $parsed);
        }

        return 'own_transfer';
    }

    /**
     * An SMS already marked "From our own SIM" that has no money-in row yet
     * (caught before those rows were made): make it. Balances are left alone.
     */
    public function backfillOwnTransfer(PhoneSms $sms): ?Transaction
    {
        if (Transaction::where('phone_sms_id', $sms->id)->exists()) {
            return null;
        }
        $wallets = $this->walletsFor($sms->sender);
        [$rule, $wallet] = $this->ruleFor($wallets, $sms->body) ?? [null, null];
        $parsed = $this->parser->parse($sms->body);
        if (! $rule || ! $wallet || ! $parsed || $parsed['amount'] === null) {
            return null;
        }
        $to = $this->accountFor(collect([$wallet]), $sms);
        $from = $this->ownAccount($parsed['number'] ?? null, $wallet, $to);
        if (! $from) {
            return null;
        }

        return $this->transactions->createOwnTransferIn($parsed + ['balance_before' => null], $to, $wallet->id, $sms->id, $sms->body, $rule, $from, null, $sms->created_at);
    }

    /** Our account of this wallet that has this number (not the one it came in on). */
    protected function ownAccount(?string $number, ?Service $wallet, ?AgentSimService $to): ?AgentSimService
    {
        return AgentSimService::ownByNumber($wallet?->id, $number, $to?->id);
    }

    /** The send money from our account [from] that this SMS is the other end of. */
    protected function ownSend(array $parsed, AgentSimService $from, ?AgentSimService $to): ?Transaction
    {
        $sent = Transaction::query()
            ->where('kind', Transaction::KIND_REQUEST)
            ->where('agent_sim_service_id', $from->id)
            ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
            ->where('amount', $parsed['amount'])
            ->where('created_at', '>=', now()->subHours(6))
            ->orderByDesc('id')
            ->get();

        $trx = $parsed['trx_id'] ?? null;
        if ($trx && ($byTrx = $sent->first(fn (Transaction $t) => $t->trx_id !== null && strcasecmp($t->trx_id, $trx) === 0))) {
            return $byTrx;
        }
        $tail = self::tail($to?->account_number ?? $to?->sim?->msisdn);
        if (! $tail) {
            return null;
        }
        // A different TrxID on our row means it is another payment.
        $same = $sent->filter(fn (Transaction $t) => ($t->trx_id === null || ! $trx) && self::tail($t->customer_number) === $tail);

        return $same->count() === 1 ? $same->first() : null;   // two alike: don't guess
    }

    protected static function tail(?string $number): ?string
    {
        return AgentSimService::numberTail($number);
    }

    /**
     * A request this phone already finished, with no SMS yet, that this SMS is
     * about: same TrxID, else same amount + customer number (last 6 hours).
     */
    protected function doneMatch(PhoneSms $sms, array $parsed, SmsRule $rule, Collection $wallets): ?Transaction
    {
        $done = Transaction::query()
            ->where('kind', Transaction::KIND_REQUEST)
            ->where('status', Transaction::SUCCESSFUL)
            ->whereNull('phone_sms_id')
            ->whereIn('service_id', $wallets->pluck('id'))
            ->when($rule->product_id, fn ($q) => $q->where('product_id', $rule->product_id))
            ->where('agent_device_id', $sms->agent_device_id)
            ->where('amount', $parsed['amount'])
            ->where('completed_at', '>=', now()->subHours(6))
            ->orderByDesc('id')
            ->get();

        if (! empty($parsed['trx_id'])) {
            $byTrx = $done->first(fn (Transaction $t) => $t->trx_id !== null && strcasecmp($t->trx_id, $parsed['trx_id']) === 0);
            if ($byTrx) {
                return $byTrx;
            }
            // A different TrxID on our row means it is another payment.
            $done = $done->whereNull('trx_id');
        }
        if (WalletSmsParser::numberFits($parsed, null) === null) {
            return null;
        }
        $same = $done->filter(fn (Transaction $t) => WalletSmsParser::numberFits($parsed, $t->customer_number) === true);

        return $same->count() === 1 ? $same->first() : null;   // two alike: don't guess
    }

    /**
     * First active rule, in the wallets' own order, whose pattern matches —
     * with the wallet it matched for (a rule may be shared by wallets).
     *
     * @return array{0: SmsRule, 1: Service}|null
     */
    protected function ruleFor(Collection $wallets, string $body): ?array
    {
        $links = SmsRule::query()->active()
            ->join('service_sms_rule as link', 'link.sms_rule_id', '=', 'sms_rules.id')
            ->whereIn('link.service_id', $wallets->pluck('id'))
            ->orderBy('link.sort_order')->orderBy('sms_rules.id')
            ->get(['sms_rules.*', 'link.service_id as link_wallet_id']);

        $rule = $links->first(fn (SmsRule $rule) => $rule->matches($body));

        return $rule ? [$rule, $wallets->firstWhere('id', $rule->link_wallet_id)] : null;
    }

    protected function accountFor(Collection $wallets, PhoneSms $sms): ?AgentSimService
    {
        return AgentSimService::query()
            ->whereIn('service_id', $wallets->filter()->pluck('id'))
            ->whereHas('sim', fn ($q) => $q->where('agent_device_id', $sms->agent_device_id)
                ->when($sms->slot, fn ($s) => $s->where('slot', $sms->slot)))
            ->first();
    }

    /** Never let a bad SMS break storing it. */
    public function safelyProcess(PhoneSms $sms): void
    {
        try {
            $this->process($sms);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return Collection<int, Service> */
    protected function walletsFor(string $sender): Collection
    {
        // Exactly — same capitals. "BKASH" is not "bKash" (SmsGuard decides what it is).
        $sender = trim($sender);

        return $this->walletsWithSender()
            ->filter(fn (Service $wallet) => in_array($sender, SmsGuard::sendersOf($wallet), true))
            ->values();
    }

    /** @return Collection<int, Service> */
    protected function walletsWithSender(): Collection
    {
        return Service::all()->filter(fn (Service $wallet) => SmsGuard::sendersOf($wallet) !== [])->values();
    }

    protected function alert(string $message): void
    {
        try {
            \App\Notifications\AdminAlert::toHoldersOf('transaction.manage', mb_substr($message, 0, 250), route('admin.transactions.pos'), 'warning');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
