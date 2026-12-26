<?php

namespace App\Livewire\Traits;

use App\Models\PhoneSms;
use App\Models\Service;
use App\Models\SmsRule;
use App\Services\Transactions\SmsGuard;
use App\Services\Transactions\WalletSmsParser;
use Illuminate\Support\Collection;
use Livewire\Attributes\Renderless;

/** The SMS rule builder's live try (resources/js/rules-editor.js, smsRule). Nothing is saved. */
trait TriesSmsRules
{
    /** How many of the last real SMS a rule is tried on. */
    protected const TRY_ON = 300;

    /**
     * An unsaved rule tried on one SMS and on the wallets' last real ones.
     * $order: its place on the wallet page; null = where it is now, or where a new rule goes.
     *
     * @return array{fits: ?bool, read: ?array, earlier: list<string>, recent: ?array{total: int, fits: int, examples: list<string>}}
     */
    #[Renderless]
    public function trySmsRule(string $body, string $pattern, array $walletIds = [], ?int $ruleId = null, ?int $order = null): array
    {
        $this->authorizeManage();
        $pattern = SmsRule::tidyPattern($pattern);
        $empty = ['fits' => null, 'read' => null, 'earlier' => [], 'recent' => null];
        if (mb_strlen($pattern) > 500 || mb_strlen($body) > 2000 || ! SmsRule::validPattern($pattern)) {
            return $empty;
        }

        $wallets = $this->walletsToTry($walletIds);
        $result = $empty;
        if (trim($body) !== '') {
            $text = SmsRule::normalise($body);
            $result['fits'] = SmsRule::regexMatches($pattern, $text);
            $result['read'] = app(WalletSmsParser::class)->parse($body);
            $result['earlier'] = $result['fits']
                ? $wallets->map(fn (Service $w) => $this->takenEarlier($w, $text, $pattern, $ruleId, $order))->filter()->values()->all()
                : [];
        }

        if (auth()->user()->can('agent.view')) {
            $bodies = $this->lastSms($wallets, self::TRY_ON);
            $hits = $bodies->filter(fn (string $b) => SmsRule::regexMatches($pattern, SmsRule::normalise($b)));
            $result['recent'] = ['total' => $bodies->count(), 'fits' => $hits->count(), 'examples' => $hits->unique()->take(3)->values()->all()];
        }

        return $result;
    }

    /** Real SMS to build from: the last different ones of these wallets (none ticked = all wallets). */
    #[Renderless]
    public function recentSmsForRule(array $walletIds = []): array
    {
        $this->authorizeManage();
        abort_unless(auth()->user()->can('agent.view'), 403);

        // One of each kind: the same SMS with other numbers is not shown again.
        return $this->lastSms($this->walletsToTry($walletIds), self::TRY_ON)
            ->unique(fn (string $b) => preg_replace('/\S*\d\S*/u', '#', SmsRule::normalise($b)))
            ->take(20)->values()->all();
    }

    /** @return Collection<int, Service> */
    protected function walletsToTry(array $ids): Collection
    {
        return Service::query()->whereIn('id', array_filter($ids, 'is_numeric'))->get();
    }

    /** "bKash: Cash out received" when a rule before this one takes the SMS. */
    protected function takenEarlier(Service $wallet, string $text, string $pattern, ?int $ruleId, ?int $order): ?string
    {
        $rules = $wallet->smsRules()->get();
        $order = $order !== null && $pattern === '.' ? max(100, $order) : $order;
        $mine = [$order ?? $rules->firstWhere('id', $ruleId)?->pivot->sort_order ?? SmsRule::nextOrder($wallet->id, $pattern), $ruleId ?? PHP_INT_MAX];

        $first = $rules->filter(fn (SmsRule $r) => $r->is_active && $r->id !== $ruleId && [(int) $r->pivot->sort_order, $r->id] < $mine)
            ->sortBy(fn (SmsRule $r) => [(int) $r->pivot->sort_order, $r->id])
            ->first(fn (SmsRule $r) => $r->matches($text));

        return $first ? "{$wallet->name}: {$first->name}" : null;
    }

    /** @return Collection<int, string> */
    protected function lastSms(Collection $wallets, int $limit): Collection
    {
        $senders = ($wallets->isEmpty() ? Service::all() : $wallets)
            ->flatMap(fn (Service $w) => SmsGuard::sendersOf($w))->unique()->values();

        return $senders->isEmpty() ? collect()
            : PhoneSms::query()->whereIn('sender', $senders)->latest('received_at')->limit($limit)->pluck('body');
    }
}
