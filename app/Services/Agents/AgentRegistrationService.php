<?php

namespace App\Services\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Device;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Gate 2 — an approved app device asks to handle actions (USSD jobs,
 * WebSocket). The admin approves it, registers its SIMs and assigns services.
 *
 * SIMs live in their own table and are matched slot by slot: the number the
 * admin registered vs the number the app reports. A mismatch or a SIM that
 * disappeared alerts staff, and only matched + active SIMs on an approved
 * agent are usable (AgentSim::isUsable()).
 */
class AgentRegistrationService
{
    /**
     * File or refresh the registration. Idempotent: the app calls it again
     * whenever the nickname or SIM numbers change.
     *
     * @param  array{nickname: string, app_version?: ?string, public_key?: ?string, meta?: array, sims?: array<int, array>}  $data
     */
    public function register(Device $device, User $user, array $data): AgentDevice
    {
        $agent = DB::transaction(function () use ($device, $user, $data) {
            // A deleted phone that signs in and registers again asks again, like a new one.
            $agent = AgentDevice::withTrashed()->firstOrNew(['device_id' => $device->id]);
            $deletedAt = $agent->deleted_at;
            $isNew = ! $agent->exists || $deletedAt !== null;
            $agent->deleted_at = null;

            $agent->fill([
                'nickname' => trim($data['nickname']),
                'app_version' => $data['app_version'] ?? $agent->app_version,
                'meta' => $data['meta'] ?? $agent->meta,
            ]);

            // Paired by QR as a service phone: the admin approved it then, not twice.
            $paired = $isNew ? app(PhonePairingService::class)->approvedServicePairing($device, $user) : null;

            if ($paired && $deletedAt && ! $paired->decided_at?->gt($deletedAt)) {
                $paired = null;   // that QR was approved before the phone was deleted
            }

            if ($isNew) {
                $agent->status = $paired ? AgentDevice::APPROVED : AgentDevice::PENDING;
                $agent->user_id = $user->id;
                $agent->status_note = null;
                if ($paired) {
                    $agent->decided_by = $paired->decided_by;
                    $agent->decided_at = now();
                    $agent->status_note = 'Approved with QR pairing';
                }
            }

            $keyChanged = false;

            // A new Keystore key on an approved phone (reinstall / swap) needs
            // a fresh approval before it may receive secrets again.
            if (array_key_exists('public_key', $data) && filled($data['public_key'])) {
                $fingerprint = hash('sha256', trim($data['public_key']));
                if ($agent->public_key_fingerprint !== null && $agent->public_key_fingerprint !== $fingerprint
                    && $agent->status === AgentDevice::APPROVED) {
                    $agent->status = AgentDevice::PENDING;
                    $agent->status_note = 'Device key changed — approve again.';
                    $keyChanged = true;
                }
                $agent->public_key = trim($data['public_key']);
                $agent->public_key_fingerprint = $fingerprint;
            }

            $agent->last_seen_at = now();
            $agent->save();

            if (array_key_exists('sims', $data)) {
                $this->syncReportedSims($agent, (array) $data['sims']);
            }
            // Reinstalled app / SIM moved here: its wallets come over from the old phone row.
            $moved = app(SimTakeover::class)->forPhone($agent);

            if ($isNew && $paired) {
                $this->alert("Phone joined with QR: \"{$agent->nickname}\" ({$device->label()})", $agent, 'info');
            } elseif ($isNew) {
                $this->alert("New phone wants to join: \"{$agent->nickname}\" ({$device->label()})", $agent, 'warning');
            } elseif ($keyChanged) {
                $this->alert("Phone \"{$agent->nickname}\" changed its device key — approval needed again", $agent, 'danger');
            }
            if ($moved) {
                $this->alert("Phone \"{$agent->nickname}\": wallets moved over from the old phone (same SIM) — " . implode(', ', $moved), $agent, 'info');
            }

            return $agent;
        });

        return $agent->fresh('sims');
    }

    /**
     * Store what the app sees in each slot. Slots missing from the report are
     * marked not-present (SIM removed); the admin's registration is kept.
     *
     * @param  array<int, array{slot: int, number?: ?string, carrier?: ?string, subscription_id?: ?string}>  $sims
     */
    public function syncReportedSims(AgentDevice $agent, array $sims): void
    {
        $reported = collect($sims)->keyBy(fn ($sim) => (int) $sim['slot']);
        $now = now();

        foreach ($reported as $slot => $sim) {
            $row = AgentSim::firstOrNew(['agent_device_id' => $agent->id, 'slot' => $slot]);
            $row->fill([
                'present_in_device' => true,
                'reported_msisdn' => AgentSim::normalize($sim['number'] ?? null),
                'reported_carrier' => $sim['carrier'] ?? null,
                'subscription_id' => isset($sim['subscription_id']) ? (string) $sim['subscription_id'] : null,
                'reported_at' => $now,
            ]);
            $this->recompute($row);
        }

        AgentSim::where('agent_device_id', $agent->id)
            ->whereNotIn('slot', $reported->keys()->all())
            ->get()
            ->each(function (AgentSim $row) use ($now) {
                $row->fill([
                    'present_in_device' => false,
                    'reported_msisdn' => null,
                    'reported_carrier' => null,
                    'subscription_id' => null,
                    'reported_at' => $now,
                ]);
                $this->recompute($row);
            });
    }

    /** Admin side: register / edit the SIM in a slot. */
    public function saveSim(AgentDevice $agent, int $slot, array $data, ?User $admin = null): AgentSim
    {
        $sim = AgentSim::firstOrNew(['agent_device_id' => $agent->id, 'slot' => $slot]);
        $sim->fill([
            'msisdn' => AgentSim::normalize($data['msisdn'] ?? null),
            'operator' => $data['operator'] ?? null,
            'label' => $data['label'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);
        $this->recompute($sim, alert: false);
        app(SimTakeover::class)->forSim($sim, $admin);

        activity('agents')->causedBy($admin)->performedOn($sim)->event($sim->wasRecentlyCreated ? 'created' : 'updated')
            ->withProperties(['slot' => $slot, 'msisdn' => $sim->msisdn, 'operator' => $sim->operator, 'match' => $sim->match_status])
            ->log("SIM {$slot} of phone \"{$agent->nickname}\" saved ({$sim->matchLabel()})");

        return $sim;
    }

    /** Recalculate and save the match status; alert staff when a SIM goes bad. */
    public function recompute(AgentSim $sim, bool $alert = true): AgentSim
    {
        $before = $sim->exists ? $sim->getOriginal('match_status') : null;
        $sim->match_status = $sim->computeMatchStatus();
        $sim->save();

        // Alert on every change into a problem state (incl. mismatch → missing).
        $wentBad = in_array($sim->match_status, AgentSim::ALERT_STATUSES, true)
            && $sim->match_status !== $before;

        if ($alert && $wentBad) {
            $agent = $sim->agentDevice;
            $detail = $sim->match_status === AgentSim::MISMATCH
                ? "registered {$sim->msisdn}, app reports {$sim->reported_msisdn}"
                : 'SIM not found in the device';
            $this->alert("SIM {$sim->slot} on phone \"{$agent->nickname}\": {$sim->matchLabel()} ({$detail})", $agent, 'danger');
        }

        return $sim;
    }

    public function approve(AgentDevice $agent, User $admin, ?string $note = null): void
    {
        $this->decide($agent, AgentDevice::APPROVED, $admin, $note);
        app(SimTakeover::class)->forPhone($agent->fresh(), $admin);
    }

    /**
     * "Pause jobs" / "Resume jobs" — from the admin panel ($by = the admin) or from
     * the phone itself ($by = null). A paused phone gets no new jobs; jobs already on
     * it finish. Requests waiting for it go to another ready phone, or wait (when
     * staff chose this phone's SIM). The app is told when an admin changed it.
     * Returns false when it already was that way.
     */
    public function setJobsPaused(AgentDevice $agent, bool $paused, ?User $by = null): bool
    {
        if ($agent->jobsPaused() === $paused) {
            return false;
        }

        $agent->update([
            'jobs_paused_at' => $paused ? now() : null,
            'jobs_paused_by' => $paused ? $by?->id : null,
        ]);

        activity('agents')->causedBy($by)->performedOn($agent)->event('updated')
            ->withProperties(['jobs_paused' => $paused, 'from' => $by ? 'admin' : 'phone'])
            ->log(($paused ? 'Paused' : 'Resumed') . " jobs on phone \"{$agent->nickname}\"" . ($by ? '' : ' (from the phone)'));

        if ($by && $agent->isApproved()) {
            app(AgentMessenger::class)->send($agent, 'phone.pause', ['paused' => $paused, 'by' => $by->name]);
        }

        return true;
    }

    public function reject(AgentDevice $agent, User $admin, ?string $note = null): void
    {
        $this->decide($agent, AgentDevice::REJECTED, $admin, $note);
    }

    public function disable(AgentDevice $agent, User $admin, ?string $note = null): void
    {
        $this->decide($agent, AgentDevice::DISABLED, $admin, $note);
    }

    /**
     * A phone nobody will use again: out of every list, signed out of the app, its wallets
     * marked removed (PINs dropped). SMS, transactions and balance checks stay. If the app
     * signs in and registers again it asks for approval again.
     *
     * @throws \DomainException while a job is on it
     */
    public function delete(AgentDevice $agent, User $admin): void
    {
        DB::transaction(function () use ($agent, $admin) {
            $busy = Transaction::where('agent_device_id', $agent->id)
                ->where(fn ($q) => $q->whereIn('status', [Transaction::PROCESSING, Transaction::WAITING])
                    ->orWhere(fn ($p) => $p->where('status', Transaction::PENDING)->whereNotNull('job_msg_id')))
                ->count();
            if ($busy > 0) {
                throw new \DomainException("{$busy} request(s) are still running on \"{$agent->nickname}\". Finish or Resolve them on the POS first.");
            }

            $this->decide($agent, AgentDevice::DISABLED, $admin, 'Deleted');
            AgentSimService::whereIn('agent_sim_id', $agent->sims()->select('id'))->get()
                ->each(fn (AgentSimService $wallet) => $wallet->markRemoved($admin));
            PersonalAccessToken::where('device_id', $agent->device_id)->delete();
            $agent->delete();

            activity('agents')->causedBy($admin)->performedOn($agent)->event('deleted')->log("Deleted phone \"{$agent->nickname}\" (history kept)");
        });
    }

    /** Back in the list, disabled: the admin approves it and adds its wallets back. */
    public function restore(AgentDevice $agent, User $admin): void
    {
        $agent->restore();
        $agent->update(['status_note' => null]);

        activity('agents')->causedBy($admin)->performedOn($agent)->event('restored')->log("Restored phone \"{$agent->nickname}\"");
    }

    protected function decide(AgentDevice $agent, string $status, User $admin, ?string $note): void
    {
        $agent->update([
            'status' => $status,
            'status_note' => $note !== null && trim($note) !== '' ? trim($note) : ($status === AgentDevice::APPROVED ? null : $agent->status_note),
            'decided_by' => $admin->id,
            'decided_at' => now(),
        ]);

        activity('agents')->causedBy($admin)->performedOn($agent)->event('updated')
            ->withProperties(['status' => $status])
            ->log(ucfirst($status) . " phone \"{$agent->nickname}\"");
    }

    protected function alert(string $message, AgentDevice $agent, string $level): void
    {
        try {
            $url = route('admin.agents.show', $agent);
        } catch (Throwable) {
            $url = null;
        }

        AdminAlert::toHoldersOf('agent.manage', $message, $url, $level);
    }
}
