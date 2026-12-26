<?php

namespace App\Services\Shops;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Which shop the signed-in user is working in.
 *
 * Staff work in the shops they are added to (shop_user); with one shop that
 * is simply their shop. An owner (permission shop.all) sees every shop and
 * may pick "All shops" to look over them together. With nobody signed in
 * (SMS, queue jobs, the console) there is no current shop: new records go to
 * the phone's shop or the default shop.
 *
 * The choice is kept in the session.
 */
class Shops
{
    public const SESSION = 'shop_id';
    public const ALL = 'all';

    /** @var array<string, mixed> per-request memo */
    protected static array $memo = [];

    /** A shop picked for one action (in a form) while looking at all shops. */
    protected static ?int $using = null;

    /** Run $do as if $shopId were picked at the top (only a shop the user may work in). */
    public static function using(int $shopId, callable $do): mixed
    {
        if (! static::allowed(auth()->user())->contains('id', $shopId)) {
            throw new \App\Services\Transactions\TransactionException('Choose the shop.');
        }
        $before = static::$using;
        static::$using = $shopId;
        try {
            return $do();
        } finally {
            static::$using = $before;
        }
    }

    public static function flush(): void
    {
        static::$memo = [];
    }

    public static function defaultId(): ?int
    {
        return static::$memo['default'] ??= (Shop::where('is_default', true)->value('id') ?? Shop::orderBy('id')->value('id'));
    }

    public static function count(): int
    {
        return static::$memo['count'] ??= Shop::active()->count();
    }

    public static function seesAll(?User $user): bool
    {
        return $user !== null && $user->can('shop.all');
    }

    /** @return Collection<int, Shop> shops the user may work in */
    public static function allowed(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }
        $key = 'allowed.' . $user->id;
        if (isset(static::$memo[$key])) {
            return static::$memo[$key];
        }
        $shops = static::seesAll($user)
            ? Shop::active()->orderByDesc('is_default')->orderBy('name')->get()
            : $user->shops()->where('is_active', true)->orderBy('name')->get();
        if ($shops->isEmpty() && ($default = Shop::find(static::defaultId()))) {
            $shops = collect([$default]);   // not added to any shop yet: the main one
        }

        return static::$memo[$key] = $shops;
    }

    /** @return array<int, int> */
    public static function allowedIds(?User $user = null): array
    {
        return static::allowed($user ?? auth()->user())->pluck('id')->all();
    }

    /**
     * The shop being looked at: an id, or null = all shops (owner's choice,
     * or nobody signed in).
     */
    public static function id(): ?int
    {
        if (static::$using !== null) {
            return static::$using;
        }
        $user = auth()->user();
        if (! $user) {
            return null;
        }
        $allowed = static::allowed($user);
        $chosen = session(static::SESSION);

        if ($chosen === static::ALL && static::seesAll($user)) {
            return null;
        }
        if ($chosen !== null && $allowed->contains('id', (int) $chosen)) {
            return (int) $chosen;
        }
        // Owner with many shops starts on all of them; everyone else on their first.
        if (static::seesAll($user) && $allowed->count() > 1) {
            return null;
        }

        return $allowed->first()?->id;
    }

    public static function current(): ?Shop
    {
        $id = static::id();

        return $id ? static::allowed(auth()->user())->firstWhere('id', $id) : null;
    }

    /** The shop a new request / entry made now belongs to. */
    public static function forNew(): ?int
    {
        return static::id() ?? (auth()->check() ? static::allowed(auth()->user())->first()?->id : null) ?? static::defaultId();
    }

    /**
     * Money moves in a shop: an owner looking at "All shops" must pick one first
     * (otherwise it would land in a shop they didn't mean).
     */
    public static function mustPick(): void
    {
        $user = auth()->user();
        if ($user && static::id() === null && static::allowed($user)->count() > 1) {
            throw new \App\Services\Transactions\TransactionException('Pick a shop at the top first — you are looking at all shops.');
        }
    }

    /** @param  int|string|null  $shop  an id, or 'all' */
    public static function choose(int|string|null $shop): void
    {
        $user = auth()->user();
        if ($shop === static::ALL && static::seesAll($user)) {
            session([static::SESSION => static::ALL]);
        } elseif ($shop !== null && static::allowed($user)->contains('id', (int) $shop)) {
            session([static::SESSION => (int) $shop]);
        }
    }

    /**
     * The other shops don't see whose number a cash out came from until the
     * customer tells them (Transaction::hidesNumber). The owner and the
     * admin's own shop see it.
     */
    public static function numbersHidden(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && ! static::seesAll($user) && ! FundBook::isOwnShop(static::current());
    }

    /** Lists: only the shop being looked at (nothing when all). */
    public static function scope(Builder $q, string $column = 'shop_id'): Builder
    {
        $id = static::id();

        return $id ? $q->where($q->qualifyColumn($column), $id) : $q;
    }

    /** Phones / SIMs: the shop's own plus the shared ones (no shop). */
    public static function scopeShared(Builder $q, string $column = 'shop_id'): Builder
    {
        $id = static::id();
        $col = $q->qualifyColumn($column);

        return $id ? $q->where(fn ($w) => $w->where($col, $id)->orWhereNull($col)) : $q;
    }

    /** Opening one record by id: any of the user's shops (or no shop). */
    public static function scopeVisible(Builder $q, string $column = 'shop_id'): Builder
    {
        $user = auth()->user();
        if (! $user || static::seesAll($user)) {
            return $q;
        }
        $col = $q->qualifyColumn($column);

        return $q->where(fn ($w) => $w->whereIn($col, static::allowedIds($user))->orWhereNull($col));
    }

    /** id => name of every shop, for labels. */
    public static function names(): Collection
    {
        return static::$memo['names'] ??= Shop::orderBy('name')->pluck('name', 'id');
    }
}
