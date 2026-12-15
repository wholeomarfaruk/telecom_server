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

        return $outcome;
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

        // The account on this SIM — of the wallet whose rule matched.
        $account = $this->accountFor($ruleWallet ? collect([$ruleWallet]) : $wallets, $sms);

        // Balance just before this SMS: commission has no SMS of its own,
        // it is the part of the balance change the amount doesn't explain.
        $before = $account?->balance !== null ? (float) $account->balance : null;
        if ($parsed) {
            $parsed['balance_before'] = $before;
        }

        // Money from one of our own SIMs (balance moved between our accounts): not a cash out.
        $from = $rule?->does === SmsRule::MONEY_IN && $parsed ? $this->ownAccount($parsed['number'] ?? null, $ruleWallet, $account) : null;

        // Money in: the balance must add up and the SMS centre be a usual one
        // (a confirm is checked in confirm(), once we know it pays a request).
        if ($rule?->does === SmsRule::MONEY_IN && $parsed && $account && ! $from) {
            // Staff already added it by hand (and our balance with it): the SMS balance is the one we have.
            $handMade = $this->transactions->manualMatch($account, $ruleWallet->id, $parsed);
            // (only a commission may still come on top: the amount itself is in already)
            $problem = $this->guard->balanceProblem($before, $parsed['balance'], (float) $parsed['amount'], '+');
            if ($problem && $handMade && $this->guard->balanceProblem($before, $parsed['balance'], 0.0, '+') === null) {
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

        // A doubtful SMS never overwrites the balance we trust.
        if ($parsed && $parsed['balance'] !== null && $account && ! $this->flagReason) {
            $account->setBalance($parsed['balance'], 'sms');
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
                if (! $parsed) {
                    return 'unreadable';
                }
                if ($rule->needs_account && ! $account) {
                    return 'no_account';
                }

                return $this->transactions->createCashOut($parsed, $account, $ruleWallet->id, $sms->id, $sms->body, $rule, $this->flagReason) ? 'money_in' : 'duplicate';

            case SmsRule::CONFIRM:
                if (! $parsed) {
                    return 'unreadable';
                }

                return $this->confirm($sms, $parsed, $rule, $wallets, $account);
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

        if ($parsed['number']) {
            $tail = substr($parsed['number'], -10);
            $match = $candidates->first(fn (Transaction $t) => substr((string) $t->customer_number, -10) === $tail);
        } else {
            // No number in the SMS (bill payments): only when it can't be anything else.
            $match = $candidates->count() === 1 ? $candidates->first() : null;
        }

        if (! $match) {
            // The phone's USSD result may have finished it already: link the SMS to it.
            if ($done = $this->doneMatch($sms, $parsed, $rule, $wallets)) {
                $this->transactions->attachSmsToDone($done, $parsed, $sms->id, $sms->body, $rule->id);

                return 'confirmed';
            }

            return 'no_match';
        }

        // It pays one of our requests: its balance must add up too. The phone may
        // have reported this very balance already (job result) — that's fine.
        if ($account) {
            $current = $account->fresh()->balance;
            $already = $current !== null && $parsed['balance'] !== null && abs((float) $current - (float) $parsed['balance']) < 0.01
                && $match->agent_sim_service_id === $account->id;
            $this->flagReason = ($already ? null : $this->guard->balanceProblem($parsed['balance_before'], $parsed['balance'], (float) $parsed['amount'], '-'))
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
            : $this->guard->balanceProblem($parsed['balance_before'] ?? null, $parsed['balance'], (float) $parsed['amount'], '+');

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
        if (! $rule || ! $wallet || ! $parsed) {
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
        $tail = self::tail($number);
        if (! $tail || ! $wallet) {
            return null;
        }

        return AgentSimService::with('sim')->where('service_id', $wallet->id)
            ->when($to, fn ($q) => $q->whereKeyNot($to->id))
            ->get()
            ->first(fn (AgentSimService $a) => self::tail($a->account_number) === $tail || self::tail($a->sim?->msisdn) === $tail);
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

    /** Last 10 digits of a mobile number ("+8801812…" = "01812…"), or null. */
    protected static function tail(?string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $number);

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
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
        if (! $parsed['number']) {
            return null;
        }
        $tail = substr($parsed['number'], -10);
        $same = $done->filter(fn (Transaction $t) => substr((string) $t->customer_number, -10) === $tail);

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
