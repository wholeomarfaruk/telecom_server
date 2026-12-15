<?php

namespace App\Services\Agents;

use App\Models\Device;
use App\Models\DeviceApproval;
use App\Models\PhonePairing;
use App\Models\User;
use App\Notifications\AdminAlert;
use App\Services\Devices\AppTokens;
use App\Services\Devices\DeviceApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sign the Android app in with a QR instead of email + password.
 *
 *  1. An admin makes a QR (Admin → Phones → Pair phone): the account the phone
 *     signs in as (a work account, or the admin's own), and whether it runs jobs.
 *     The QR holds the server address and a one-time code; only its hash is kept.
 *  2. The app scans it and sends the code with its device id + secret
 *     (POST /api/app/pair). The pairing is now "scanned" and the admins see the
 *     phone (brand, model) and approve or reject it.
 *  3. The app asks again every few seconds; once approved it gets its token
 *     (the pairing is "used", the code is dead). The device is approved for that
 *     account (gate 1) and, for a service phone, its registration is approved
 *     on arrival (gate 2): one approval, not two.
 */
class PhonePairingService
{
    public function create(User $admin, User $user, bool $servicePhone): array
    {
        $code = Str::random(40);

        $pairing = PhonePairing::create([
            'code_hash' => hash('sha256', $code),
            'user_id' => $user->id,
            'service_phone' => $servicePhone,
            'status' => PhonePairing::OPEN,
            'created_by' => $admin->id,
            'expires_at' => now()->addMinutes((int) config('agents.pairing.scan_minutes', 10)),
        ]);

        activity('agents')->causedBy($admin)->performedOn($pairing)->event('created')
            ->log("QR pairing #{$pairing->id} made for {$user->name}");

        return [$pairing, $code];
    }

    /** What the QR holds: the app reads the server address from it. */
    public function payload(string $code, ?string $server = null): string
    {
        return json_encode([
            'type' => 'telecom-pair',
            'v' => 1,
            'server' => rtrim($server ?: (string) config('agents.pairing.server_url'), '/'),
            'code' => $code,
        ], JSON_UNESCAPED_SLASHES);
    }

    public function find(string $code): ?PhonePairing
    {
        return PhonePairing::where('code_hash', hash('sha256', $code))->first();
    }

    /**
     * The app sent the code (first scan, or asking again). Returns the pairing,
     * now scanned (waiting), approved or used by this device.
     *
     * @throws PairingDenied
     */
    public function scan(string $code, Device $device, Request $request, array $meta = []): PhonePairing
    {
        return DB::transaction(function () use ($code, $device, $request, $meta) {
            $pairing = PhonePairing::where('code_hash', hash('sha256', $code))->lockForUpdate()->first();

            if (! $pairing) {
                throw new PairingDenied('pair_invalid', 'This QR code is not valid. Ask the admin for a new one.', 422);
            }
            if ($pairing->device_id !== null && $pairing->device_id !== $device->id) {
                throw new PairingDenied('pair_taken', 'Another phone already used this QR code. Ask the admin for a new one.', 409);
            }
            if ($pairing->status === PhonePairing::REJECTED) {
                throw new PairingDenied('pair_rejected', 'The admin rejected this phone.', 403);
            }
            if ($pairing->status === PhonePairing::USED) {
                throw new PairingDenied('pair_used', 'This QR code was already used. Ask the admin for a new one.', 409);
            }
            if ($pairing->isExpired()) {
                throw new PairingDenied('pair_expired', 'This QR code has expired. Ask the admin for a new one.', 410);
            }

            if ($pairing->status === PhonePairing::OPEN) {
                $pairing->update([
                    'status' => PhonePairing::SCANNED,
                    'device_id' => $device->id,
                    'scan_meta' => array_filter($meta, fn ($v) => $v !== null && $v !== ''),
                    'scanned_ip' => $request->ip(),
                    'scanned_at' => now(),
                    'expires_at' => now()->addMinutes((int) config('agents.pairing.approve_minutes', 30)),
                ]);

                $this->alert("Phone scanned a QR to sign in as {$pairing->user?->name}: {$pairing->phoneLabel()} — approve it");
            }

            return $pairing;
        });
    }

    public function approve(PhonePairing $pairing, User $admin): void
    {
        $this->decide($pairing, PhonePairing::APPROVED, $admin);

        // Gate 1: this device may sign in as this account.
        $approval = DeviceApproval::firstOrNew(['device_id' => $pairing->device_id, 'user_id' => $pairing->user_id]);
        $approval->fill([
            'status' => DeviceApproval::APPROVED,
            'source' => Device::SOURCE_APP,
            'request_ip' => $pairing->scanned_ip,
            'request_meta' => $pairing->scan_meta,
            'request_count' => ($approval->request_count ?? 0) + 1,
            'last_requested_at' => $pairing->scanned_at ?? now(),
            'note' => 'Paired with QR',
            'decided_by' => $admin->id,
            'decided_at' => now(),
        ])->save();
        DeviceApprovalService::forget($pairing->device_id, $pairing->user_id);
    }

    public function reject(PhonePairing $pairing, User $admin): void
    {
        $this->decide($pairing, PhonePairing::REJECTED, $admin);
    }

    /** Approved → the app's token (once). */
    public function claim(PhonePairing $pairing, Device $device): string
    {
        $claimed = PhonePairing::whereKey($pairing->id)->where('status', PhonePairing::APPROVED)->where('device_id', $device->id)
            ->update(['status' => PhonePairing::USED, 'used_at' => now()]);
        if (! $claimed) {
            throw new PairingDenied('pair_used', 'This QR code was already used. Ask the admin for a new one.', 409);
        }

        return app(AppTokens::class)->issue($pairing->user, $device);
    }

    /** A service phone paired by QR is approved when it registers (no second approval). */
    public function approvedServicePairing(Device $device, User $user): ?PhonePairing
    {
        return PhonePairing::where('device_id', $device->id)->where('user_id', $user->id)
            ->whereIn('status', [PhonePairing::APPROVED, PhonePairing::USED])
            ->where('service_phone', true)
            ->latest('id')->first();
    }

    protected function decide(PhonePairing $pairing, string $status, User $admin): void
    {
        $fresh = PhonePairing::whereKey($pairing->id)->first();
        if (! $fresh || $fresh->status !== PhonePairing::SCANNED || $fresh->isExpired()) {
            throw new PairingDenied('pair_not_waiting', 'This pairing is no longer waiting for approval.', 409);
        }

        $pairing->update(['status' => $status, 'decided_by' => $admin->id, 'decided_at' => now()]);

        activity('agents')->causedBy($admin)->performedOn($pairing)->event('updated')
            ->withProperties(['status' => $status, 'device_id' => $pairing->device_id, 'user_id' => $pairing->user_id])
            ->log(ucfirst($status) . " QR pairing #{$pairing->id} ({$pairing->phoneLabel()} as {$pairing->user?->name})");
    }

    protected function alert(string $message): void
    {
        try {
            AdminAlert::toHoldersOf('agent.manage', $message, route('admin.agents.index'), 'warning');
        } catch (Throwable) {
            // Never block the scan on a notification.
        }
    }
}
