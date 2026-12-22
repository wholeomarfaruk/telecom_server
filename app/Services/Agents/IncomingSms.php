<?php

namespace App\Services\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\PhoneSms;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Stores an SMS a phone received — exactly once.
 *
 * A phone may send the same SMS again (lost reply, reconnect, app restart,
 * reinstall). It is recognised as a duplicate and NOT stored when:
 *
 *   1. the phone's own SMS id was already stored for this phone, or
 *   2. its fingerprint (phone + slot + sender + text + receive second)
 *      already exists — works without an id, and across reinstalls, or
 *   3. no receive time was sent and the same phone + slot + sender + text
 *      arrived within the last DUPLICATE_WINDOW_MINUTES.
 *
 * The same text received again LATER (a new SMS) has a different receive
 * time, so it is stored.
 */
class IncomingSms
{
    public const STORED = 'stored';
    public const DUPLICATE = 'duplicate';
    public const INVALID = 'invalid';

    public const DUPLICATE_WINDOW_MINUTES = 10;

    /** @return array{status: string, sms: ?PhoneSms} */
    public function record(AgentDevice $phone, array $data): array
    {
        // A wallet app's notification (something done on the app sends no SMS): kept as that wallet's SMS.
        $source = ($data['source'] ?? 'sms') === 'app' ? 'app' : 'sms';
        $package = null;
        if ($source === 'app') {
            $notice = app(WalletNotices::class)->asSms($phone, $data);
            if (! $notice) {
                return ['status' => self::INVALID, 'sms' => null];   // not a known wallet app on this phone
            }
            [$data, $package] = [$notice['data'], $notice['package']];
        }

        $from = trim((string) ($data['from'] ?? ''));
        $body = (string) ($data['body'] ?? '');
        if ($from === '' || trim($body) === '') {
            return ['status' => self::INVALID, 'sms' => null];
        }

        $from = mb_substr($from, 0, 50);
        $body = mb_substr($body, 0, 5000);
        $slot = isset($data['slot']) && is_numeric($data['slot']) && (int) $data['slot'] > 0 ? (int) $data['slot'] : null;
        $appId = isset($data['id']) && (string) $data['id'] !== '' ? mb_substr((string) $data['id'], 0, 64) : null;
        $receivedAt = $this->parseTime($data['received_at'] ?? null);

        // 1. The phone's own id.
        if ($appId !== null && ($existing = PhoneSms::where('agent_device_id', $phone->id)->where('app_sms_id', $appId)->first())) {
            return ['status' => self::DUPLICATE, 'sms' => $existing];
        }

        // 2. Same SMS by content + time.
        $fingerprint = $receivedAt ? PhoneSms::fingerprint($phone->id, $slot, $from, $body, $receivedAt) : null;
        if ($fingerprint !== null && ($existing = PhoneSms::where('fingerprint', $fingerprint)->first())) {
            return ['status' => self::DUPLICATE, 'sms' => $existing];
        }

        // 3. No time sent: same text from the same sender just now.
        if ($receivedAt === null && ($existing = PhoneSms::inConversation($phone->id, $slot, $from)
            ->where('body', $body)
            ->where('created_at', '>=', now()->subMinutes(self::DUPLICATE_WINDOW_MINUTES))
            ->first())) {
            return ['status' => self::DUPLICATE, 'sms' => $existing];
        }

        // The number it arrived on: the SIM in that slot (admin's number, else
        // the app's), else a "to" the app sent. Saved with the SMS so it stays
        // right after a SIM swap.
        $sim = $slot ? AgentSim::where('agent_device_id', $phone->id)->where('slot', $slot)->first() : null;
        $receiver = $sim?->msisdn ?? $sim?->reported_msisdn ?? AgentSim::normalize(isset($data['to']) ? (string) $data['to'] : null);

        try {
            $sms = PhoneSms::create([
                'agent_device_id' => $phone->id,
                'agent_sim_id' => $sim?->id,
                'slot' => $slot,
                'receiver' => $receiver ? mb_substr($receiver, 0, 20) : null,
                // SMS centre the phone saw (Android SmsMessage.getServiceCenterAddress()); SmsGuard checks it.
                'smsc' => isset($data['smsc']) && trim((string) $data['smsc']) !== '' ? mb_substr(trim((string) $data['smsc']), 0, 30) : null,
                'sender' => $from,
                'body' => $body,
                'received_at' => $receivedAt ?? now(),
                'app_sms_id' => $appId,
                'fingerprint' => $fingerprint,
                'source' => $source,
                'app_package' => $package,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The same SMS arrived twice at the same moment (socket + HTTP).
            return ['status' => self::DUPLICATE, 'sms' => null];
        }

        // Wallet SMS → cash-out entries, request confirmations, balances.
        app(\App\Services\Transactions\SmsTransactions::class)->safelyProcess($sms);

        return ['status' => self::STORED, 'sms' => $sms];
    }

    /** Epoch seconds / milliseconds or a date string; null when missing or unreadable. */
    protected function parseTime(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                $seconds = (int) $value > 9_999_999_999 ? intdiv((int) $value, 1000) : (int) $value;

                return Carbon::createFromTimestamp($seconds);
            }

            return Carbon::parse((string) $value);
        } catch (Throwable) {
            return null;
        }
    }
}
