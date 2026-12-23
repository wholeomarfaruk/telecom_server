<?php

namespace App\Services\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSimService;
use App\Models\Service;
use App\Services\Transactions\SmsGuard;

/**
 * Something done on a wallet app (bKash, Nagad …) sends no SMS, only the app's
 * notification. The agent phone reads those notifications and sends them like
 * SMS: { source: "app", package, from, body, received_at, id }.
 *
 * The package must be exactly one the wallet lists (Admin → Services → wallet →
 * "Wallet app"): an app can only post notifications as itself, so a known
 * package is the wallet itself — no fake sender is possible. The notice is then
 * kept as that wallet's SMS, on the SIM that holds the wallet's account on this
 * phone, and read by the same SMS rules.
 */
class WalletNotices
{
    /** Known wallet apps (Google Play ids), used when a wallet lists none of its own. */
    public const DEFAULTS = [
        'bkash' => ['com.bKash.customerapp', 'com.bkash.businessapp'],
        'nagad' => ['com.konasl.nagad'],
        'rocket' => ['com.dbbl.mbs.apps.main'],   // check on the phone: Settings → Apps → Rocket → App details
        'upay' => ['bd.com.upay.customer', 'bd.com.ucb.upay'],
    ];

    /** @return list<string> */
    public static function packagesOf(?Service $wallet): array
    {
        if (! $wallet) {
            return [];
        }
        $own = array_values(array_filter(array_map('trim', (array) ($wallet->settings['app_packages'] ?? []))));

        return $own ?: (self::DEFAULTS[$wallet->code] ?? []);
    }

    /**
     * The notice as a wallet SMS (from = the wallet's own sender, slot = its SIM),
     * or null when the package isn't a known wallet app or the phone has no such account.
     *
     * @return array{data: array, package: string}|null
     */
    public function asSms(AgentDevice $phone, array $data): ?array
    {
        $package = trim((string) ($data['package'] ?? $data['from'] ?? ''));
        if ($package === '') {
            return null;
        }

        $wallet = self::walletOf($package);
        $sender = $wallet ? (SmsGuard::sendersOf($wallet)[0] ?? null) : null;
        if (! $wallet || ! $sender) {
            return null;
        }

        $account = self::accountOn($phone, $wallet, isset($data['slot']) ? (int) $data['slot'] : null);
        if (! $account) {
            return null;
        }

        return [
            'package' => mb_substr($package, 0, 100),
            'data' => ['from' => $sender, 'slot' => $account->sim->slot, 'smsc' => null, 'to' => null] + $data,
        ];
    }

    /** The wallet whose app this package is (exact match), or null. */
    public static function walletOf(?string $package): ?Service
    {
        $package = trim((string) $package);

        return $package === '' ? null : Service::all()->first(fn (Service $w) => in_array($package, self::packagesOf($w), true));
    }

    /** The SIM account of this wallet on this phone (the app is logged in to it): the only one, or the one in $slot. */
    public static function accountOn(AgentDevice $phone, Service $wallet, ?int $slot = null): ?AgentSimService
    {
        $accounts = AgentSimService::with('sim')->where('service_id', $wallet->id)->where('is_active', true)
            ->whereHas('sim', fn ($q) => $q->where('agent_device_id', $phone->id))->get();

        return $accounts->count() === 1 ? $accounts->first() : $accounts->first(fn ($a) => $a->sim?->slot === (int) $slot);
    }
}
