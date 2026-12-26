<?php

namespace App\Services\Transactions;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\OfferCheck;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Agents\AgentMessenger;
use App\Services\Agents\PhoneConnections;
use App\Services\Shops\Shops;
use App\Support\UssdMenu;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Offer check: which offers does the operator have for this customer number (GP
 * Power Load …)? The phone dials the operator wallet's "check_offers…" action, turns
 * every page of the list and reports them all. Nothing is bought.
 *
 * Staff pick one and it becomes an ordinary recharge request (fund, PIN, limits, SMS
 * as always) that carries the offer: the phone dials the same code, finds the offer by
 * its text, types its number and goes on with the action's other steps (the PIN).
 *
 * The action (Admin → Services → the operator's wallet): code check_offers, or
 * check_offers_amount … — any code that starts so; steps with an "offers" step where
 * the list comes. When its code has {{amount}} it is the one used "with amount".
 */
class OfferChecks
{
    public const ACTION = 'check_offers';

    /** Pages the phone turns at most. */
    public const MAX_PAGES = 12;

    /** No word from the phone for this long: failed. */
    protected const ANSWER_SECONDS = 240;

    /** An offer may be picked for this long; then look again. */
    public const FRESH_MINUTES = 30;

    // ── Which action ────────────────────────────────────────────────────

    /** Recharge tiles whose operator wallet can check offers. */
    public static function tiles(): Collection
    {
        // One look for all: POS asks this at every refresh.
        $offers = static::offerActions()->groupBy('service_id');

        return $offers->isEmpty() ? collect() : ServiceAction::tiles('pos')
            ->filter(fn (ServiceAction $a) => $a->product->isMobileRecharge() && static::actionsFor($a, $offers->get($a->service_id, collect()))->isNotEmpty())->values();
    }

    /** @return Collection<int, ServiceAction> its wallet's offer actions, the operator's own first */
    public static function actionsFor(ServiceAction $recharge, ?Collection $offers = null): Collection
    {
        $operator = count($recharge->operators ?? []) === 1 ? $recharge->operators[0] : null;

        return ($offers ?? static::offerActions($recharge->service_id))
            ->filter(fn (ServiceAction $a) => (empty($a->operators) || $operator === null || $a->supportsOperator($operator)))
            ->sortBy(fn (ServiceAction $a) => empty($a->operators) ? 1 : 0)->values();
    }

    /** Every wallet's (or one's) working offer actions. */
    protected static function offerActions(?int $serviceId = null): Collection
    {
        return ServiceAction::with('script')->when($serviceId, fn ($q) => $q->where('service_id', $serviceId))
            ->where('code', 'like', self::ACTION . '%')->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (ServiceAction $a) => str_starts_with($a->code, self::ACTION) && static::listStep($a) !== null);
    }

    /** With an amount the code that takes it, else (or when there is none) the one without. */
    public static function actionFor(ServiceAction $recharge, bool $withAmount): ?ServiceAction
    {
        [$with, $without] = static::actionsFor($recharge)->partition(fn (ServiceAction $a) => static::asksAmount($a));

        return $withAmount ? ($with->first() ?? $without->first()) : $without->first();
    }

    public static function asksAmount(ServiceAction $action): bool
    {
        return (bool) preg_match('/\{\{\s*amount\s*\}\}/i', $action->ussd_code . json_encode(static::readSteps($action)));
    }

    protected static function listStep(ServiceAction $action): ?int
    {
        $index = array_search('offers', array_column($action->stepsFor(null), 'action'), true);

        return $index === false ? null : $index;
    }

    /** Only up to the list: what comes after it buys. */
    protected static function readSteps(ServiceAction $action): array
    {
        return array_slice($action->stepsFor(null), 0, (static::listStep($action) ?? -1) + 1);
    }

    protected static function readUsesPin(ServiceAction $action): bool
    {
        return (bool) preg_match('/\{\{\s*PIN\s*\}\}/i', $action->ussd_code . json_encode([static::readSteps($action), $action->allRules()]));
    }

    // ── Check ───────────────────────────────────────────────────────────

    public function start(int $rechargeActionId, string $number, float|string|null $amount, User $by): OfferCheck
    {
        $recharge = ServiceAction::usable()->with(['service', 'product'])->find($rechargeActionId);
        if (! $recharge || ! $recharge->product->isMobileRecharge()) {
            throw new TransactionException('Choose the operator.');
        }
        $clean = TransactionService::numberFor($recharge->product, $number) ?? throw new TransactionException(TransactionService::numberError($recharge->product));
        $amount = blank($amount) ? null : round((float) $amount, 2);
        if ($amount !== null && $amount <= 0) {
            throw new TransactionException('Enter a right amount, or leave it empty.');
        }
        $action = static::actionFor($recharge, $amount !== null);
        if (! $action) {
            throw new TransactionException(static::actionsFor($recharge)->isEmpty()
                ? "Offer check is not set up for {$recharge->service->name}." : 'This operator needs the amount to show its offers.');
        }

        // Pressed twice: the one on its way answers.
        $running = OfferCheck::visible()->where('status', OfferCheck::PENDING)->where('service_action_id', $action->id)->where('customer_number', $clean)
            ->where('updated_at', '>=', now()->subSeconds(self::ANSWER_SECONDS))->get()
            ->first(fn (OfferCheck $c) => ($c->amount === null ? null : (float) $c->amount) === $amount);
        if ($running) {
            return $running;
        }

        $account = $this->accountFor($action);
        $phone = $account->sim->agentDevice;
        $msgId = (string) Str::uuid();
        $check = OfferCheck::create([
            'shop_id' => Shops::forNew(),
            'recharge_action_id' => $recharge->id,
            'service_action_id' => $action->id,
            'agent_sim_service_id' => $account->id,
            'agent_device_id' => $phone->id,
            'created_by' => $by->id,
            'customer_number' => $clean,
            'amount' => $amount,
            'msg_id' => $msgId,
            'status' => OfferCheck::PENDING,
            'note' => 'Sent to ' . $phone->nickname . ' · SIM ' . $account->sim->slot,
        ]);

        $vars = static::vars($clean, $amount, $account->account_kind);
        app(AgentMessenger::class)->send($phone, 'job.assign', [
            'transaction' => null,
            'purpose' => 'offers',
            'slot' => $account->sim->slot,
            'wallet' => $recharge->service->code,
            'action' => $action->code,
            'ussd_code' => TransactionService::render((string) $action->ussd_code, $vars),
            'steps' => static::fill(static::readSteps($action), $vars),
            'rules' => static::fill($action->allRules(), $vars),
            'offers' => ['mode' => 'collect', 'max_pages' => self::MAX_PAGES],
            'timeout_seconds' => max(120, (int) $action->timeout_seconds),
            ...TransactionService::jobGuards(),
            'requires_pin' => static::readUsesPin($action),
        ], $msgId);

        return $check;
    }

    /** A connected phone with this operator's retailer SIM, the freest one. No balance is needed. */
    protected function accountFor(ServiceAction $action): AgentSimService
    {
        $live = app(PhoneConnections::class)->connectedIds();
        if ($live === null) {
            throw new TransactionException('The phones can\'t be reached right now (WebSocket server offline).');
        }
        $needsPin = static::readUsesPin($action);
        $busy = Transaction::whereIn('agent_device_id', $live)->whereNotNull('job_msg_id')
            ->whereIn('status', [Transaction::PENDING, Transaction::PROCESSING])->pluck('agent_device_id')
            ->concat(OfferCheck::whereIn('agent_device_id', $live)->where('status', OfferCheck::PENDING)->pluck('agent_device_id'))->countBy();

        $account = AgentSimService::with('sim.agentDevice')->where('service_id', $action->service_id)->where('is_active', true)->get()
            ->filter(fn (AgentSimService $a) => $a->sim?->is_active && $a->sim->match_status === AgentSim::MATCHED
                && $a->sim->agentDevice?->isApproved() && ! $a->sim->agentDevice->jobsPaused() && in_array($a->sim->agentDevice->id, $live, true)
                && (! $action->account_kind || $a->account_kind === $action->account_kind)
                && (! $needsPin || $a->hasPin()))
            ->sortBy(fn (AgentSimService $a) => $busy[$a->sim->agent_device_id] ?? 0)->first();

        return $account ?? throw new TransactionException('No connected phone has a ready SIM of this operator.');
    }

    protected static function vars(string $number, ?float $amount, ?string $type): array
    {
        return ['msisdn' => $number, 'number' => $number, 'account' => $number, 'contact' => '',
            'amount' => $amount === null ? '' : TransactionService::amountText($amount), 'type' => (string) $type, 'reference' => ''];
    }

    protected static function fill(array $list, array $vars): array
    {
        return array_map(fn ($s) => isset($s['value']) && is_string($s['value']) ? ['value' => TransactionService::render($s['value'], $vars)] + $s : $s, $list);
    }

    // ── From the phone ──────────────────────────────────────────────────

    public static function find(AgentDevice $phone, array $data): ?OfferCheck
    {
        $msgId = $data['msg_id'] ?? null;

        return is_string($msgId) ? OfferCheck::where('msg_id', $msgId)->where('agent_device_id', $phone->id)->first() : null;
    }

    /** "May I dial?" @return array{go: bool, reason: ?string} */
    public function mayDial(OfferCheck $check, int $attempt): array
    {
        $no = fn (string $why) => ['go' => false, 'reason' => $why];
        if ($check->status !== OfferCheck::PENDING) {
            return $no('The offer check is over');
        }
        if ($attempt > 1) {
            return $no('It was tried already');
        }
        $check->forceFill(['note' => 'The phone is reading the offers…', 'updated_at' => now()])->save();

        return ['go' => true, 'reason' => null];
    }

    /** "app-job-status": where it is in the phone's line. */
    public function progress(OfferCheck $check, array $data): void
    {
        if ($check->status !== OfferCheck::PENDING) {
            return;
        }
        $position = (int) ($data['position'] ?? 0);
        match ($data['state'] ?? null) {
            'queued' => $check->forceFill(['note' => 'Waiting in the phone\'s line' . ($position > 0 ? " (#{$position})" : ''), 'updated_at' => now()])->save(),
            'running' => $check->forceFill(['note' => 'The phone is reading the offers…', 'updated_at' => now()])->save(),
            'unknown' => $this->fail($check, 'The phone has no record of this check. Try again.'),
            default => null,
        };
    }

    /** "app-job-result" with `pages`: every page of the list, in order. */
    public function applyResult(OfferCheck $check, array $data): void
    {
        if (in_array($check->status, [OfferCheck::DONE, OfferCheck::EMPTY], true)) {
            return;   // sent again
        }

        $pages = collect(is_array($data['pages'] ?? null) ? $data['pages'] : [])->filter(fn ($p) => is_string($p) && trim($p) !== '')
            ->map(fn ($p) => mb_substr($p, 0, 2000))->take(self::MAX_PAGES + 1)->values();
        $offers = [];
        foreach ($pages as $i => $page) {
            foreach (UssdMenu::offers($page) as $value => $text) {
                // A page shown twice, or a list that starts over.
                $offers[mb_strtolower($text)] ??= ['page' => $i + 1, 'value' => (string) $value, 'text' => $text, 'price' => UssdMenu::price($text)];
            }
        }

        $said = trim((string) (is_string($data['response'] ?? null) ? $data['response'] : ''));
        $why = trim((string) (is_string($data['reason'] ?? null) ? $data['reason'] : ''));
        if ($offers) {
            $check->update(['status' => OfferCheck::DONE, 'pages' => $pages->all(), 'offers' => array_values($offers),
                'note' => $why !== '' ? mb_substr($why, 0, 250) : null, 'done_at' => now()]);

            return;
        }
        if (str_contains($why, "can't run inside a USSD session")) {
            $why = 'The app on this phone is too old for offer checks. Update it.';
        }
        $check->update([
            'status' => $said !== '' ? OfferCheck::EMPTY : OfferCheck::FAILED,
            'pages' => $pages->isNotEmpty() ? $pages->all() : ($said !== '' ? [mb_substr($said, 0, 2000)] : null),
            'note' => mb_substr($why !== '' ? $why : 'No offer list came', 0, 250), 'done_at' => now(),
        ]);
    }

    public function deliveryFailed(string $msgId): void
    {
        if ($check = OfferCheck::where('msg_id', $msgId)->where('status', OfferCheck::PENDING)->first()) {
            $this->fail($check, 'The phone did not get it. Try again.');
        }
    }

    /** Checks the phone never answered, and old ones nobody needs. */
    public function expire(): void
    {
        OfferCheck::where('status', OfferCheck::PENDING)->where('updated_at', '<', now()->subSeconds(self::ANSWER_SECONDS))
            ->update(['status' => OfferCheck::FAILED, 'note' => 'The phone did not answer. Try again.', 'done_at' => now()]);
        OfferCheck::where('created_at', '<', now()->subDays(30))->delete();
    }

    protected function fail(OfferCheck $check, string $why): void
    {
        $check->update(['status' => OfferCheck::FAILED, 'note' => $why, 'done_at' => now()]);
    }

    /** The PIN, only when the code or a step before the list types it. */
    public static function pinFor(string $msgId): ?string
    {
        $check = OfferCheck::with('action')->where('msg_id', $msgId)->first();

        return $check?->action && static::readUsesPin($check->action) ? AgentSimService::find($check->agent_sim_service_id)?->pin : null;
    }

    // ── Buy ─────────────────────────────────────────────────────────────

    /**
     * The picked offer as the request keeps it (transactions.offer). It must be
     * for this tile and number, and its own price.
     */
    public function forRequest(int $checkId, int $index, ServiceAction $action, string $number, float $amount): array
    {
        $check = OfferCheck::visible()->where('status', OfferCheck::DONE)->find($checkId);
        $offer = $check?->offers[$index] ?? null;
        if (! $offer || $check->created_at->lt(now()->subMinutes(self::FRESH_MINUTES))) {
            throw new TransactionException('These offers are old. Check offers again.');
        }
        if ($check->recharge_action_id !== $action->id || $check->customer_number !== $number) {
            throw new TransactionException("The offer is for {$check->customer_number}. Check offers again for another number or operator.");
        }
        if ($offer['price'] !== null && abs($offer['price'] - $amount) >= 0.01) {
            throw new TransactionException('This offer costs ৳' . TransactionService::amountText($offer['price']) . '.');
        }

        return ['check_id' => $check->id, 'action_id' => $check->service_action_id, 'page' => $offer['page'], 'value' => $offer['value'], 'text' => $offer['text'],
            // What the code was dialed with: the same list must come.
            'amount' => $check->amount !== null ? (float) $check->amount : null];
    }

    /** What the job for a request with an offer runs instead of the recharge script. */
    public static function jobFor(Transaction $tx, ServiceAction $action): array
    {
        $vars = static::vars($tx->customer_number, isset($tx->offer['amount']) ? (float) $tx->offer['amount'] : (float) $tx->amount, $tx->account_type);

        return [
            'action' => $action->code,
            'ussd_code' => TransactionService::render((string) $action->ussd_code, $vars),
            'steps' => static::fill($action->stepsFor(null), $vars),
            'rules' => static::fill($action->allRules(), $vars),
            'offers' => ['mode' => 'pick', 'max_pages' => self::MAX_PAGES, 'value' => $tx->offer['value'], 'text' => $tx->offer['text']],
            'timeout_seconds' => max(120, (int) $action->timeout_seconds),
            'requires_pin' => $action->usesPin(),
        ];
    }
}
