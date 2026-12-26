<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a service can do (recharge, send money, balance…) and how the app
 * performs it: the USSD code, the step script and issue-handling rules.
 *
 * steps: [{ "action": "dial|reply|wait|offers", "value": "*247#", "expect": "regex", "final": bool }, …]
 *        "offers": a list over one or more pages; value = the key for the next page (empty: as the screen says)
 * script_id: a library script (UssdScript) to run instead of steps.
 * type_scripts: { "postpaid": 5 } — a library script for a customer type (the service's
 *        input: prepaid / postpaid / personal / agent); other types run the usual script.
 * rule_set_ids: library issue rules (UssdRuleSet) used after the action's own rules.
 *        values may use placeholders: {{msisdn}}, {{amount}}, {{PIN}} …
 * rules: [{ "match": "regex", "action": "reply|reply_option|ask_user|abort|retry|wait", … }, …]
 */
class ServiceAction extends Model
{
    public const STEP_ACTIONS = ['dial', 'reply', 'wait', 'offers'];
    public const RULE_ACTIONS = ['reply', 'reply_option', 'ask_user', 'abort', 'retry', 'wait'];

    protected $fillable = [
        'service_id', 'product_id', 'operators', 'account_kind', 'fee_rules', 'limit_group', 'limits', 'code', 'name', 'ussd_code', 'script_id', 'steps', 'type_scripts', 'rules', 'rule_set_ids',
        'timeout_seconds', 'requires_pin', 'is_active', 'show_in_pos', 'show_in_customer', 'tile_order',
    ];

    /** Where a tile can show: Admin → Services → Display. */
    public const PLACES = ['pos' => 'show_in_pos', 'customer' => 'show_in_customer'];

    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'type_scripts' => 'array',
            'rule_set_ids' => 'array',
            'rules' => 'array',
            'operators' => 'array',
            'fee_rules' => 'array',
            'limits' => 'array',
            'requires_pin' => 'boolean',
            'is_active' => 'boolean',
            'show_in_pos' => 'boolean',
            'show_in_customer' => 'boolean',
            'tile_order' => 'integer',
        ];
    }

    /** Linked to a service, and action, wallet and service all on. */
    /** Fee the wallet takes from our account for this amount (when no SMS / balance tells it). */
    public function expectedFee(float $amount): ?float
    {
        return $this->fee_rules ? \App\Support\MoneyRules::fee($this->fee_rules, $amount) : null;
    }

    public function feeRulesText(): string
    {
        return \App\Support\MoneyRules::text($this->fee_rules);
    }

    /**
     * Which of the wallet's limits this action uses on an account of this kind
     * (set by hand, else from its service): money to a customer is "cash in"
     * from an agent account but "send money" from a personal one; agent
     * cashout → cash_out; DPDC → payment; recharge → recharge.
     */
    public function limitGroupFor(?string $accountKind = null): ?string
    {
        if ($this->limit_group) {
            return $this->limit_group;
        }
        $product = $this->product;
        $code = (string) $product?->code;
        $kind = $accountKind ?? $this->account_kind;

        return match (true) {
            $product === null => null,
            $product->category === 'mobile_recharge' => 'recharge',
            $product->category === 'bill_payment' => 'payment',
            str_contains($code, 'received') => null,   // money coming in, not sent
            str_contains($code, 'cashout') || str_contains($code, 'cash_out') => 'cash_out',
            $product->category === 'money_transfer' => $kind === 'agent' ? 'cash_in' : 'send_money',
            default => null,
        };
    }

    public static function limitLabel(?string $group, ?string $fallback = null): string
    {
        return $group ? (\App\Support\LimitRules::GROUPS[$group] ?? $group) : (string) $fallback;
    }

    public function scopeUsable(Builder $q): Builder
    {
        return $q->whereNotNull('product_id')->where('is_active', true)
            ->whereHas('service', fn ($s) => $s->where('is_active', true))
            ->whereHas('product', fn ($p) => $p->where('is_active', true));
    }

    /** Ordered tiles for one place (pos | customer), or every usable one when null. */
    public static function tiles(?string $place = null): Collection
    {
        return static::query()->usable()->with(['service', 'product'])
            ->when($place, fn ($q) => $q->where(self::PLACES[$place], true))
            ->get()
            ->sortBy(fn (self $a) => [$a->tile_order, $a->service->sort_order, $a->product->sort_order, $a->id])
            ->values();
    }

    public function shownIn(string $place): bool
    {
        return (bool) $this->{self::PLACES[$place]};
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** The customer-facing service this action performs (DPDC meter, mobile recharge …). */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Does a run of this action (for this customer type) need the account's
     * PIN? "Uses PIN" on the action, or a step that types {{PIN}}. One rule for the router (an
     * account without a PIN can't run it), the job (the PIN goes along) and
     * the phone's config.
     */
    public function usesPin(?string $type = null): bool
    {
        return (bool) $this->requires_pin || str_contains((string) json_encode($this->stepsFor($type)), '{{PIN}}');
    }

    /**
     * The steps a run uses: the customer type's library script (GP postpaid …),
     * else the action's library script, else its own steps.
     */
    public function stepsFor(?string $type): array
    {
        $own = $type !== null ? ($this->type_scripts[$type] ?? null) : null;
        if (is_array($own) && $own !== []) {
            return $own;   // written inline (older form)
        }
        if (is_numeric($own) && ($script = UssdScript::find((int) $own))) {
            return $script->steps ?? [];
        }

        return $this->script?->steps ?? ($this->steps ?? []);
    }

    /** Does this action's script (any type) or its rules use {{name}} / {{name|default}}? */
    public function usesVar(string $name): bool
    {
        $scripts = [$this->stepsFor(null), $this->allRules()];
        foreach (array_keys($this->type_scripts ?? []) as $type) {
            $scripts[] = $this->stepsFor($type);
        }

        return (bool) preg_match('/\{\{\s*' . preg_quote($name, '/') . '\s*(\||\}\})/i', (string) json_encode($scripts, JSON_UNESCAPED_UNICODE));
    }

    /** Issue rules a run uses: the action's own first, then its library sets in order. */
    public function allRules(): array
    {
        $ids = array_map('intval', $this->rule_set_ids ?? []);
        $sets = $ids ? UssdRuleSet::whereIn('id', $ids)->get()->keyBy('id') : collect();

        return array_merge($this->rules ?? [], ...array_map(fn ($id) => $sets->get($id)?->rules ?? [], $ids));
    }

    /** Library script this action runs (instead of its own steps). */
    public function script(): BelongsTo
    {
        return $this->belongsTo(UssdScript::class, 'script_id');
    }

    /** Mobile recharge only: does this action serve that operator? (no list = all) */
    public function supportsOperator(?string $operator): bool
    {
        return empty($this->operators) || ($operator !== null && in_array($operator, $this->operators, true));
    }

    /** Tile icon: the service's own logo (bKash Cash In), else the wallet's (bKash). */
    public function logoUrl(): ?string
    {
        return $this->product?->logoUrl() ?? $this->service?->logoUrl();
    }
}
