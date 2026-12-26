<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer request (recharge, cash in, DPDC …; money goes out) or money
 * received (cash out from a customer; money comes in). Status changes go
 * through App\Services\Transactions\TransactionService only.
 */
class Transaction extends Model
{
    public const KIND_REQUEST = 'request';
    public const KIND_CASH_OUT = 'cash_out_received';

    // Request statuses
    public const REQUESTED = 'requested';
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const WAITING = 'waiting';
    public const SUCCESSFUL = 'successful';
    public const FAILED = 'failed';
    public const REVIEW = 'review';
    public const CANCELLED = 'cancelled';
    // Money received
    public const UNSETTLED = 'unsettled';
    public const SETTLED = 'settled';

    /** Still moving — a phone may be working on it. */
    public const ACTIVE = [self::PENDING, self::PROCESSING, self::WAITING];
    public const FINAL = [self::SUCCESSFUL, self::FAILED, self::CANCELLED, self::SETTLED];

    public const PAY_UNPAID = 'unpaid';
    public const PAY_PAID = 'paid';
    public const PAY_DUE = 'due';
    public const PAY_REFUNDED = 'refunded';
    /** Sent to one of our own SIMs: not a sale, no customer pays, the cash drawer doesn't move. */
    public const PAY_TRANSFER = 'transfer';

    public const HIDDEN_NUMBER = '•••••••••••';

    public const ACCOUNT_TYPES = ['prepaid' => 'Prepaid', 'postpaid' => 'Postpaid', 'personal' => 'Personal', 'agent' => 'Agent'];

    protected $fillable = [
        'shop_id', 'reference', 'kind', 'direction', 'status', 'payment_status',
        'product_id', 'service_id', 'service_action_id', 'customer_number', 'contact_number', 'operator', 'account_type',
        'amount', 'charged', 'customer_name', 'profile_id', 'face_score', 'note', 'send_reference',
        'agent_sim_service_id', 'preferred_account_id', 'agent_device_id', 'slot', 'account_number', 'job_msg_id',
        'trx_id', 'balance_before', 'balance_after', 'commission', 'fee', 'fee_manual', 'manual', 'response', 'sms_body', 'proof_path', 'phone_sms_id', 'sms_rule_id', 'status_reason', 'flag_reason', 'verified_by', 'verified_at',
        'channel', 'created_by', 'sent_by', 'sent_at', 'processing_at', 'job_asked_at', 'job_alive_at', 'completed_at', 'settled_by', 'settled_at',
        'job_started_at', 'job_tries', 'ask_id', 'ask_screen', 'ask_until', 'ask_answer', 'ask_reply', 'offer',
    ];

    protected static function booted(): void
    {
        // The customer's khata always follows the transaction (due → owes, paid / failed → not),
        // and a finished one teaches us the customer's number.
        // The shop staff work in (a customer's request: their shop, else the main one).
        // A cash out that came by SMS has no shop yet: the shop that settles it (gives
        // the cash) takes it.
        static::creating(function (Transaction $tx) {
            $tx->shop_id ??= auth()->check() ? \App\Services\Shops\Shops::forNew()
                : ($tx->kind === self::KIND_CASH_OUT ? null : \App\Services\Shops\Shops::defaultId());
        });

        static::saved(function (Transaction $tx) {
            app(\App\Services\Shops\CommissionBook::class)->transactionSaved($tx);   // what the shop earns by it
            if (! $tx->wasRecentlyCreated && ! $tx->wasChanged(['profile_id', 'payment_status', 'status', 'charged', 'amount', 'fee', 'shop_id'])) {
                return;
            }
            $book = app(\App\Services\Customers\CustomerBook::class);
            $book->sync($tx);
            app(\App\Services\Shops\CashBook::class)->syncTransaction($tx);   // the shop's cash drawer follows too
            app(\App\Services\Shops\FundBook::class)->syncTransaction($tx);   // and the shop's fund
            if ($tx->profile_id && in_array($tx->status, [self::SUCCESSFUL, self::SETTLED], true)
                && ($tx->wasChanged(['status', 'profile_id']) || $tx->wasRecentlyCreated)) {
                $book->learn($tx);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'charged' => 'decimal:2',
            'balance_before' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'commission' => 'decimal:2',
            'fee' => 'decimal:2',
            'fee_manual' => 'boolean',
            'manual' => 'boolean',
            'sent_at' => 'datetime',
            'verified_at' => 'datetime',
            'processing_at' => 'datetime',
            'job_asked_at' => 'datetime',
            'job_alive_at' => 'datetime',
            'job_started_at' => 'datetime',
            'job_tries' => 'integer',
            'ask_until' => 'datetime',
            'offer' => 'array',
            'ask_reply' => 'array',
            'completed_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    /**
     * The wallet adds commission into the balance (no SMS of its own):
     *   commission = after − (before + amount)   money in
     *   commission = after − (before − amount)   money out
     * Null when a balance is missing, or the gap is too big to be commission
     * (more than 5% of the amount, or ৳10 on small amounts): then another
     * transaction moved the balance in between (a missed SMS…), so don't guess.
     * Negative = a fee was taken.
     */
    /**
     * What we kept from the customer; null when not recorded.
     *   money out (-): customer paid − amount sent        (200 for a 199 recharge → 1)
     *   money in  (+): amount received − cash we gave out (1000 in, 985 given → 15)
     */
    public function serviceCharge(): ?float
    {
        if ($this->charged === null) {
            return null;
        }

        return round($this->direction === '+' ? (float) $this->amount - (float) $this->charged : (float) $this->charged - (float) $this->amount, 2);
    }

    /** What the shop got from the admin for this one (CommissionBook). */
    public function shopCommissions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CommissionEntry::class)->where('type', CommissionEntry::EARN);
    }

    /**
     * The profit the signed-in user may see: the admin's (with what the wallet
     * gave), or the shop's own: its commission + the extra it took from the
     * customer − the wallet's fee, which its fund paid.
     */
    public function shownProfit(): ?float
    {
        if (! \App\Services\Shops\Shops::walletProfitHidden()) {
            return $this->profit();
        }
        $commission = round((float) $this->shopCommissions->sum('amount'), 2);
        if ($commission == 0.0 && $this->charged === null && ! $this->shopFee()) {
            return null;
        }

        return round($commission + (float) $this->serviceCharge() - $this->shopFee(), 2);
    }

    /** The wallet's fee as the shop's fund paid it (FundBook: money out only). */
    public function shopFee(): float
    {
        return $this->direction === '-' ? (float) $this->fee : 0.0;
    }

    /** Service charge + commission − fee the wallet took from us. */
    public function profit(): ?float
    {
        if ($this->charged === null && $this->commission === null && $this->fee === null) {
            return null;
        }

        return round((float) $this->serviceCharge() + (float) $this->commission - (float) $this->fee, 2);
    }

    /**
     * Split a balance change into [commission, fee].
     *
     * net = after − (before ± amount): commission adds to it, a fee takes from it.
     * An SMS that states the fee ("Fee Tk 18.50") or the commission wins; with no
     * balance to compare, the action's expected fee is used.
     *
     * @return array{0: ?float, 1: ?float}
     */
    public static function splitChange(mixed $before, mixed $after, mixed $amount, string $direction, ?float $smsFee = null, ?float $smsCommission = null, ?float $expectedFee = null): array
    {
        $net = static::commissionFrom($before, $after, $amount, $direction);
        $nz = fn (?float $v) => $v === null || abs($v) < 0.005 ? null : round($v, 2);

        if ($net === null) {
            return [$nz($smsCommission), $nz($smsFee ?? $expectedFee)];
        }
        if ($smsFee !== null) {
            return [$nz($smsCommission ?? $net + $smsFee), $nz($smsFee)];
        }
        $commission = $smsCommission ?? max($net, 0.0);

        return [$nz($commission), $nz(max($commission - $net, 0.0))];
    }

    /** What the customer owes / paid: the bill when recorded, else the amount. */
    public function billAmount(): float
    {
        return (float) ($this->charged ?? $this->amount);
    }

    /** A doubtful cash out (SmsGuard) nobody has checked yet: it can't be settled. */
    public function needsCheck(): bool
    {
        return $this->kind === self::KIND_CASH_OUT && $this->flag_reason !== null && $this->verified_at === null;
    }

    /** Numbers of a cash out not settled yet are not shown to the other shops: the customer must say it. */
    public function hidesNumber(?User $user = null): bool
    {
        return $this->kind === self::KIND_CASH_OUT && $this->status !== self::SETTLED
            && strlen($this->numberDigits()) >= 3 && \App\Services\Shops\Shops::numbersHidden($user);
    }

    /** The customer's number as the signed-in user may see it. */
    public function shownNumber(): ?string
    {
        return $this->hidesNumber() ? self::HIDDEN_NUMBER : $this->customer_number;
    }

    /** A text about this transaction (SMS, history …) with the number taken out if it is hidden. */
    public function shownText(?string $text): ?string
    {
        $text = self::withoutCommission($text);
        if (! filled($text) || ! $this->hidesNumber()) {
            return $text;
        }

        return self::withoutNumbers(str_replace([(string) $this->customer_number, $this->numberDigits()], self::HIDDEN_NUMBER, $text));
    }

    /**
     * An SMS as the other shops see it: without what the wallet gave us
     * ("Comm: Tk 2.00"), and without the wallet's balance, which gives it away.
     */
    public static function withoutCommission(?string $text): ?string
    {
        if (! filled($text) || ! \App\Services\Shops\Shops::walletProfitHidden()) {
            return $text;
        }
        $money = '(?:(?:Tk\.?|BDT|Taka|৳)\s*)?[\d,]+(?:\.\d+)?(?:-\d+(?:\.\d+)?)?(?:\s*(?:Tk|BDT|Taka|টাকা)(?!\w))?\.?[ \t]*';

        if (\App\Services\Shops\Shops::hides('balance')) {
            $text = preg_replace('/Low balance \([^)]*\)/u', 'Low balance', $text);   // ServiceRouter tells what is left
        }

        return preg_replace([
            '/\bComm(?:ission)?\s*(?:of\s*)?:?\s*' . $money . '/iu',
            '/(Balance doesn\'t add up)\s*:.*?SMS says ৳-?[\d,]+(?:\.\d+)?/iu',   // SmsGuard spells the balances out
            '/(?:\b(?:your|new|current|main|sale|product|account|available|a\/c)\s+)*(?:\bBal(?:ance)?|ব্যালেন্স)(?:\s*(?::|=|\bis\b|\bnow\b|হল|হলো|\bof\s+product\(s\)|\b(?:EasyLoad|eTopUP)\b))*\s*' . $money . '/iu',
        ], ['', '$1', ''], $text);
    }

    /** Any mobile / wallet number in a text → dots. */
    public static function withoutNumbers(?string $text): string
    {
        return preg_replace('/(?<!\d)(?:\+?88)?01[\dXx*]{3}[- ]?[\dXx*]{6,7}(?!\d)/', self::HIDDEN_NUMBER, (string) $text);
    }

    /** What the customer said: at least the last 3 digits, or the whole number. */
    public function numberMatches(string $said): bool
    {
        $said = self::localDigits($said);
        $number = $this->numberDigits();

        return strlen($said) >= 3 && (str_ends_with($number, $said)
            || (strlen($said) >= 11 && str_starts_with($number, $said)));   // Rocket: 11 digits + a check digit
    }

    protected function numberDigits(): string
    {
        return self::localDigits((string) $this->customer_number);
    }

    /** "+880 1911-000222" → 01911000222 */
    protected static function localDigits(string $number): string
    {
        return preg_replace('/^(?:00)?880?(?=1\d{9})/', '0', preg_replace('/\D+/', '', $number));
    }

    /** List search. A hidden number (or its customer) can't be found by typing it. */
    public function scopeSearchText(Builder $q, string $search): Builder
    {
        return $q->where(fn ($s) => $s
            ->where('reference', 'like', "%{$search}%")
            ->orWhere('trx_id', 'like', "%{$search}%")
            ->orWhere(fn ($n) => $n
                ->where(fn ($w) => $w->where('customer_number', 'like', "%{$search}%")->orWhere('customer_name', 'like', "%{$search}%"))
                ->when(\App\Services\Shops\Shops::numbersHidden(), fn ($h) => $h
                    ->where(fn ($w) => $w->where('kind', '!=', self::KIND_CASH_OUT)->orWhere('status', self::SETTLED)))));
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * The wallet / operator refused it as a repeat of a recent one — so the same
     * one most likely went already:
     *   bKash  "Possible duplicate request, call 16247 for details."
     *   Robi   "Recharge failed. Reason: The mobile number … cannot use the same recharge service within 2.00 minutes of last successful transaction …"
     *   BL     "The mobile number … cannot use the any recharge service within 3.00 minutes of last successful transaction as last transfer amount is same as current requested amount."
     *   GP SMS "Failed due to 115:Duplicate transaction detected. Ref no : BD…"
     */
    public const DUPLICATE_NOTICE = '/duplicate|within\s*[\d.]+\s*min(?:ute)?s?\s*of\s*(?:the\s*)?last|same\s*recharge\s*service|same\s*as\s*current\s*requested|try\s*(?:again\s*)?after\s*[\d.]+\s*min/i';

    /**
     * In Bangla: what its answer means and what staff should do, or null.
     *
     * @return array{key: string, what: string, todo: string}|null
     */
    public function guide(): ?array
    {
        return \App\Services\Transactions\ResponseGuide::forTransaction($this);
    }

    /** Its last USSD screen was such a "repeat" notice (it waits for the wallet SMS). */
    public function isDuplicateNotice(): bool
    {
        return $this->response !== null && preg_match(self::DUPLICATE_NOTICE, $this->response) === 1;
    }

    public static function commissionFrom(mixed $before, mixed $after, mixed $amount, string $direction): ?float
    {
        if (! is_numeric($before) || ! is_numeric($after) || ! is_numeric($amount)) {
            return null;
        }

        $diff = round((float) $after - ((float) $before + ($direction === '+' ? 1 : -1) * (float) $amount), 2);

        return abs($diff) <= max((float) $amount * 0.05, 10) ? $diff : null;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(ServiceAction::class, 'service_action_id');
    }

    /** The SMS rule that caught it (money in) or confirmed it. */
    public function smsRule(): BelongsTo
    {
        return $this->belongsTo(SmsRule::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AgentSimService::class, 'agent_sim_service_id')->withoutGlobalScope(AgentSimService::IN_USE);   // a removed SIM's history too
    }

    /** The SIM's number in local form: +8801711000001 → 01711000001. */
    public function simNumber(): ?string
    {
        return $this->account_number ? preg_replace('/^\+?880(?=1)/', '0', $this->account_number) : null;
    }

    /** "Realme Counter 1 SIM 1 (01711000001)" */
    public function simLabel(string $sep = ' '): ?string
    {
        if (! $this->phone) {
            return null;
        }

        return $this->phone->nickname
            . ($this->slot ? $sep . 'SIM ' . $this->slot : '')
            . ($this->simNumber() ? ' (' . $this->simNumber() . ')' : '');
    }

    public function phone(): BelongsTo
    {
        return $this->belongsTo(AgentDevice::class, 'agent_device_id')->withTrashed();   // a deleted phone's history too
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** Only the shop being looked at (all for the owner's "All shops"), plus cash outs no shop has taken yet. */
    public function scopeInShop(Builder $q): Builder
    {
        return \App\Services\Shops\Shops::scopeShared($q);
    }

    /** One the signed-in user may open: any of their shops. */
    public function scopeVisible(Builder $q): Builder
    {
        return \App\Services\Shops\Shops::scopeVisible($q);
    }

    /** What the phone runs: the offer list's action when an offer was picked (OfferChecks), else its own. */
    public function runAction(): ?ServiceAction
    {
        return $this->offer ? ServiceAction::find($this->offer['action_id'] ?? 0) : $this->action;
    }

    public function runUsesPin(): bool
    {
        return (bool) $this->runAction()?->usesPin($this->offer ? null : $this->account_type);
    }

    /** The phone stopped at a USSD list and still waits for staff to choose. */
    public function scopeAskingStaff(Builder $q): Builder
    {
        return $q->where('status', self::PROCESSING)->whereNotNull('ask_id')->whereNull('ask_answer')->where('ask_until', '>', now());
    }

    /** The customer (Master profile). */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TransactionEvent::class)->orderBy('id');
    }

    public function scopeRequests(Builder $q): Builder
    {
        return $q->where('kind', self::KIND_REQUEST);
    }

    public function scopeCashOuts(Builder $q): Builder
    {
        return $q->where('kind', self::KIND_CASH_OUT);
    }

    public function isRequest(): bool
    {
        return $this->kind === self::KIND_REQUEST;
    }

    /** "bKash · Cash in", "Mobile recharge · GP" … */
    public function title(): string
    {
        if ($this->kind === self::KIND_CASH_OUT) {
            return trim(($this->wallet?->name ?? 'Wallet') . ' · ' . ($this->smsRule?->name ?? 'Cash out received'));
        }

        $parts = array_filter([$this->wallet?->name, $this->product?->name]);

        return $parts ? implode(' · ', $parts) : 'Request';
    }

    public function logoUrl(): ?string
    {
        return $this->product?->logoUrl() ?? $this->wallet?->logoUrl();
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::REQUESTED => 'New',
            self::PENDING => 'Pending',
            self::PROCESSING => 'Processing',
            self::WAITING => 'Waiting SMS',
            self::SUCCESSFUL => 'Successful',
            self::FAILED => 'Failed',
            self::REVIEW => 'Check',
            self::CANCELLED => 'Cancelled',
            self::UNSETTLED => 'Unsettled',
            self::SETTLED => 'Settled',
            default => ucfirst($status),
        };
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            self::REQUESTED => 'bg-indigo-50 text-indigo-600',
            self::PENDING => 'bg-amber-50 text-amber-600',
            self::PROCESSING, self::WAITING => 'bg-sky-50 text-sky-600',
            self::SUCCESSFUL, self::SETTLED => 'bg-emerald-50 text-emerald-600',
            self::FAILED => 'bg-red-50 text-red-500',
            self::REVIEW, self::UNSETTLED => 'bg-orange-50 text-orange-600',
            default => 'bg-gray-100 text-gray-500',
        };
    }

    public static function paymentColor(?string $payment): string
    {
        return match ($payment) {
            self::PAY_PAID => 'bg-emerald-50 text-emerald-600',
            self::PAY_DUE => 'bg-red-50 text-red-500',
            self::PAY_REFUNDED => 'bg-gray-100 text-gray-500',
            self::PAY_TRANSFER => 'bg-indigo-50 text-indigo-600',
            default => 'bg-amber-50 text-amber-600',
        };
    }

    public static function paymentLabel(?string $payment): string
    {
        return $payment === self::PAY_TRANSFER ? 'Own transfer' : ucfirst((string) $payment);
    }

    /** Money moved between our own SIMs (either end): nobody paid, nobody is paid. */
    public function isOwnTransfer(): bool
    {
        return $this->payment_status === self::PAY_TRANSFER;
    }
}
