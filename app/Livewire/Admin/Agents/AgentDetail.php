<?php

namespace App\Livewire\Admin\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Service;
use App\Services\Agents\AgentRegistrationService;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Admin → Agents → one phone: approve it, register its SIMs (matched against
 * what the app reports) and assign services to each SIM.
 */
class AgentDetail extends Component
{
    public const OPERATORS = [
        'gp' => 'Grameenphone',
        'robi' => 'Robi',
        'airtel' => 'Airtel',
        'banglalink' => 'Banglalink',
        'teletalk' => 'Teletalk',
    ];

    public AgentDevice $agent;

    public string $nickname = '';

    // SIM modal
    public bool $simModal = false;
    public ?int $simSlot = null;
    public bool $simIsNew = false;
    public bool $simSlotLocked = false;
    public string $simMsisdn = '';
    public string $simOperator = '';
    public string $simLabel = '';
    public bool $simActive = true;

    // SMS modal (send from one SIM)
    public bool $smsModal = false;
    public ?int $smsSimId = null;
    public string $smsTo = '';
    public string $smsText = '';

    // Services modal (one SIM)
    public bool $servicesModal = false;
    public ?int $servicesSimId = null;
    public ?int $assignmentId = null;
    public string $assignServiceId = '';
    public string $assignAccount = '';
    public string $assignKind = '';
    public string $assignLimit = '';
    public string $assignLimits = '';   // this SIM's own limits: "send_money: 25000/day, 200000/month"
    public string $assignPin = '';
    public string $assignBalance = '';
    public bool $assignClearPin = false;
    public bool $assignActive = true;

    public function mount(AgentDevice $agent): void
    {
        abort_unless(auth()->user()->can('agent.view'), 403);
        $this->agent = $agent;
        $this->nickname = $agent->nickname;
    }


    protected function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);
    }

    /** "Pause jobs" / "Resume jobs": no new jobs while paused; jobs already on it finish. */
    public function toggleJobsPaused(): void
    {
        $this->authorizeManage();

        $paused = ! $this->agent->jobsPaused();
        app(AgentRegistrationService::class)->setJobsPaused($this->agent, $paused, auth()->user());
        $this->agent->refresh();

        $this->dispatch('toast', ['type' => 'success', 'message' => $paused ? 'Jobs paused — no new jobs go to this phone' : 'Jobs resumed']);
    }

    public function approve(): void
    {
        $this->authorizeManage();
        app(AgentRegistrationService::class)->approve($this->agent, auth()->user());
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Phone approved']);
    }

    public function reject(?string $note = null): void
    {
        $this->authorizeManage();
        app(AgentRegistrationService::class)->reject($this->agent, auth()->user(), $note);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Phone rejected']);
    }

    public function disable(?string $note = null): void
    {
        $this->authorizeManage();
        app(AgentRegistrationService::class)->disable($this->agent, auth()->user(), $note);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Phone disabled']);
    }

    public function saveNickname(): void
    {
        $this->authorizeManage();
        $this->validate(['nickname' => 'required|string|max:60']);
        $this->agent->update(['nickname' => trim($this->nickname)]);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Nickname saved']);
    }

    // ── WebSocket ───────────────────────────────────────────────────────

    /** Test message: the app should answer with app-received { msg_id }. */
    public function sendPing(): void
    {
        $this->authorizeManage();

        if (! $this->agent->isApproved()) {
            $this->dispatch('toast', ['type' => 'error', 'message' => 'Approve the phone first — only approved phones can connect.']);

            return;
        }

        $message = app(\App\Services\Agents\AgentMessenger::class)->send($this->agent, 'ping', ['note' => 'Test from admin panel']);

        $this->dispatch('toast', $message->error
            ? ['type' => 'error', 'message' => \App\Services\Agents\PhoneConnections::driver() === 'pusher'
                ? 'Could not reach Pusher — check the PUSHER_* keys in .env'
                : 'Could not reach the WebSocket server — is `php artisan reverb:start` running?']
            : ['type' => 'success', 'message' => 'Ping sent — waiting for the app to reply']);
    }

    // ── SIMs ────────────────────────────────────────────────────────────

    public function openSim(?int $slot = null): void
    {
        $this->authorizeManage();
        $this->resetValidation();

        $sim = $slot !== null ? $this->agent->sims()->where('slot', $slot)->first() : null;
        $usedSlots = $this->agent->sims()->whereNotNull('msisdn')->pluck('slot')->all();

        $this->simIsNew = $sim === null || $sim->msisdn === null;
        $this->simSlotLocked = $slot !== null;   // editing a row: its slot can't move
        $this->simSlot = $slot ?? collect(range(1, (int) config('agents.max_sims', 4)))->first(fn ($s) => ! in_array($s, $usedSlots, true));
        $this->simMsisdn = (string) ($sim?->msisdn ?? $sim?->reported_msisdn ?? '');
        $this->simOperator = (string) ($sim?->operator ?? $this->guessOperator($sim?->reported_carrier));
        $this->simLabel = (string) ($sim?->label ?? '');
        $this->simActive = $sim?->is_active ?? true;
        $this->simModal = true;
    }

    public function saveSim(): void
    {
        $this->authorizeManage();
        $this->validate([
            'simSlot' => 'required|integer|min:1|max:' . (int) config('agents.max_sims', 4),
            'simMsisdn' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{6,20}$/'],
            'simOperator' => ['nullable', Rule::in(array_keys(self::OPERATORS))],
            'simLabel' => 'nullable|string|max:60',
        ], [], ['simMsisdn' => 'number', 'simSlot' => 'slot', 'simOperator' => 'operator']);

        // "Add SIM" must not overwrite a slot that is already registered.
        if (! $this->simSlotLocked && $this->agent->sims()->where('slot', (int) $this->simSlot)->whereNotNull('msisdn')->exists()) {
            $this->addError('simSlot', "SIM {$this->simSlot} is already registered — edit it from its row.");

            return;
        }

        $sim = app(AgentRegistrationService::class)->saveSim($this->agent, (int) $this->simSlot, [
            'msisdn' => $this->simMsisdn,
            'operator' => $this->simOperator ?: null,
            'label' => $this->simLabel ?: null,
            'is_active' => $this->simActive,
        ], auth()->user());

        $this->simModal = false;
        $this->dispatch('toast', [
            'type' => $sim->match_status === AgentSim::MISMATCH ? 'warning' : 'success',
            'message' => "SIM {$sim->slot} saved — {$sim->matchLabel()}",
        ]);
    }

    public function toggleSim(int $simId): void
    {
        $this->authorizeManage();
        $sim = $this->agent->sims()->findOrFail($simId);
        $sim->update(['is_active' => ! $sim->is_active]);
        $this->dispatch('toast', ['type' => 'success', 'message' => "SIM {$sim->slot} " . ($sim->is_active ? 'enabled' : 'disabled')]);
    }

    // ── SMS from a SIM ──────────────────────────────────────────────────

    public function toggleSms(int $simId): void
    {
        $this->authorizeManage();
        $sim = $this->agent->sims()->findOrFail($simId);
        $sim->update(['sms_enabled' => ! $sim->sms_enabled]);
        $this->dispatch('toast', ['type' => 'success', 'message' => "SMS from SIM {$sim->slot} " . ($sim->sms_enabled ? 'on' : 'off')]);
    }

    public function openSms(int $simId): void
    {
        $this->authorizeManage();
        $this->resetValidation();
        $this->smsSimId = $this->agent->sims()->findOrFail($simId)->id;
        $this->smsModal = true;
    }

    public function sendSms(): void
    {
        $this->authorizeManage();
        $this->validate([
            'smsTo' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{6,20}$/'],
            'smsText' => 'required|string|max:1000',
        ], [], ['smsTo' => 'number', 'smsText' => 'message']);

        $sim = $this->agent->sims()->findOrFail($this->smsSimId);
        $response = app(\App\Sms\SmsManager::class)->sendNow(
            new \App\Sms\DTO\SmsMessage($this->smsTo, $this->smsText, context: 'manual', meta: ['agent_sim_id' => $sim->id]),
            \App\Sms\Drivers\ShopPhoneDriver::KEY,
        );

        if (! $response->success) {
            $this->addError('smsTo', $response->errorMessage);

            return;
        }

        $this->reset(['smsModal', 'smsTo', 'smsText']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "SMS sent to the phone (SIM {$sim->slot}) — waiting for it to send"]);
    }

    public function deleteSim(int $simId): void
    {
        $this->authorizeManage();
        $sim = $this->agent->sims()->findOrFail($simId);

        // Its wallets have history: never delete them (the SIM row would take them along).
        // We no longer have the SIM: its wallets are removed, the SIM is turned off; both keep their history.
        $accounts = AgentSimService::withRemoved()->where('agent_sim_id', $sim->id)->get();
        if ($accounts->contains(fn (AgentSimService $a) => $a->hasHistory())) {
            $accounts->reject(fn (AgentSimService $a) => $a->isRemoved())->each(fn (AgentSimService $a) => $a->markRemoved(auth()->user()));
            $sim->update(['is_active' => false]);
            activity('agents')->causedBy(auth()->user())->event('updated')
                ->log("SIM {$sim->slot} ({$sim->msisdn}) of phone \"{$this->agent->nickname}\" removed: its wallets keep their history, no longer our own numbers");
            $this->dispatch('toast', ['type' => 'success', 'message' => "SIM {$sim->slot} removed. Its wallets keep their history (Add back any time)."]);

            return;
        }

        $sim->delete();

        activity('agents')->causedBy(auth()->user())->event('deleted')
            ->log("Removed SIM {$sim->slot} ({$sim->msisdn}) from phone \"{$this->agent->nickname}\"");
        $this->dispatch('toast', ['type' => 'success', 'message' => "SIM {$sim->slot} removed"]);
    }

    protected function guessOperator(?string $carrier): string
    {
        $carrier = strtolower((string) $carrier);

        return match (true) {
            str_contains($carrier, 'grameen') || $carrier === 'gp' => 'gp',
            str_contains($carrier, 'robi') => 'robi',
            str_contains($carrier, 'airtel') => 'airtel',
            str_contains($carrier, 'banglalink') => 'banglalink',
            str_contains($carrier, 'teletalk') => 'teletalk',
            default => '',
        };
    }

    // ── Services per SIM ────────────────────────────────────────────────

    public function openServices(int $simId): void
    {
        $this->servicesSimId = $this->agent->sims()->findOrFail($simId)->id;
        $this->resetAssignForm();
        $this->servicesModal = true;
    }

    public function editAssignment(int $assignmentId): void
    {
        $this->authorizeManage();
        $assignment = $this->assignment($assignmentId);

        $this->resetValidation();
        $this->assignmentId = $assignment->id;
        $this->assignServiceId = (string) $assignment->service_id;
        $this->assignAccount = (string) $assignment->account_number;
        $this->assignKind = (string) $assignment->account_kind;
        $this->assignLimit = $assignment->daily_limit !== null ? (string) $assignment->daily_limit : '';
        $this->assignLimits = \App\Support\LimitRules::text($assignment->limits);
        $this->assignPin = '';
        $this->assignClearPin = false;
        $this->assignActive = $assignment->is_active;
        $this->assignBalance = $assignment->balance !== null ? (string) (float) $assignment->balance : '';
    }

    public function resetAssignForm(): void
    {
        $this->resetValidation();
        $this->reset(['assignmentId', 'assignServiceId', 'assignAccount', 'assignKind', 'assignLimit', 'assignLimits', 'assignPin', 'assignClearPin', 'assignBalance']);
        $this->assignActive = true;
    }

    public function saveAssignment(): void
    {
        $this->authorizeManage();
        $sim = $this->agent->sims()->findOrFail($this->servicesSimId);

        if (! $this->assignmentId && ctype_digit($this->assignServiceId)
            && AgentSimService::withRemoved()->where('agent_sim_id', $sim->id)->where('service_id', (int) $this->assignServiceId)->whereNotNull('removed_at')->exists()) {
            $this->addError('assignServiceId', 'This wallet was removed from this SIM. Use "Add back" below: its history stays with it.');

            return;
        }

        $this->validate([
            'assignServiceId' => ['required', 'integer', Rule::exists('services', 'id'),
                Rule::unique('agent_sim_service', 'service_id')->where('agent_sim_id', $sim->id)->ignore($this->assignmentId)],
            'assignAccount' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{6,20}$/'],
            'assignKind' => ['nullable', Rule::in(array_keys(AgentSimService::KINDS))],
            'assignLimit' => 'nullable|numeric|min:0|max:9999999999',
            'assignBalance' => 'nullable|numeric|min:0|max:999999999',
            'assignPin' => ['nullable', 'string', 'regex:/^[0-9]{4,8}$/'],
        ], ['assignPin.regex' => 'The PIN must be 4–8 digits.', 'assignServiceId.unique' => 'This SIM already has this wallet.'],
            ['assignServiceId' => 'wallet', 'assignAccount' => 'account number', 'assignLimit' => 'daily limit', 'assignPin' => 'PIN', 'assignBalance' => 'balance']);

        try {
            $ownLimits = \App\Support\LimitRules::parse($this->assignLimits);
        } catch (\InvalidArgumentException $e) {
            $this->addError('assignLimits', $e->getMessage());

            return;
        }

        $assignment = $this->assignmentId ? $this->assignment($this->assignmentId) : new AgentSimService(['agent_sim_id' => $sim->id]);
        $service = Service::findOrFail((int) $this->assignServiceId);

        // Switched to another wallet: the old wallet's PIN and balance don't belong to it.
        if ($assignment->exists && (int) $assignment->service_id !== $service->id) {
            $assignment->forceFill(['pin' => null, 'pin_set_at' => null, 'balance' => null, 'balance_updated_at' => null, 'balance_source' => null]);
        }

        // The service decides whether a PIN is needed and how long it is.
        if ($service->pin_required) {
            if ($this->assignPin !== '' && $service->pin_length && strlen($this->assignPin) !== $service->pin_length) {
                $this->addError('assignPin', "{$service->name} PIN must be {$service->pin_length} digits.");

                return;
            }
            $keepsPin = $assignment->exists && $assignment->pin !== null && ! $this->assignClearPin;
            if ($this->assignPin === '' && ! $keepsPin) {
                $this->addError('assignPin', "{$service->name} needs a PIN.");

                return;
            }
        } else {
            // Never keep a PIN for a wallet that doesn't use one.
            $this->assignPin = '';
            $assignment->forceFill(['pin' => null, 'pin_set_at' => null]);
        }

        $assignment->fill([
            'service_id' => (int) $this->assignServiceId,
            'account_number' => $this->assignAccount !== '' ? AgentSim::normalize($this->assignAccount) : null,
            'account_kind' => $this->assignKind !== '' ? $this->assignKind : null,
            'daily_limit' => $this->assignLimit !== '' ? $this->assignLimit : null,
            'limits' => $ownLimits,
            'is_active' => $this->assignActive,
        ]);

        // Write-only: a blank PIN field keeps the stored one.
        if ($this->assignPin !== '') {
            $assignment->pin = $this->assignPin;
            $assignment->pin_set_at = now();
        } elseif ($this->assignClearPin) {
            $assignment->pin = null;
            $assignment->pin_set_at = null;
        }

        $assignment->save();

        // Balance typed by the admin (blank = leave as it is).
        if ($this->assignBalance !== '' && ($assignment->balance === null || (float) $assignment->balance !== (float) $this->assignBalance)) {
            $assignment->setBalance($this->assignBalance, 'manual');
        }

        activity('agents')->causedBy(auth()->user())->performedOn($sim)->event('updated')
            ->withProperties(['service_id' => $assignment->service_id, 'pin_changed' => $this->assignPin !== '' || $this->assignClearPin])
            ->log("Service \"{$assignment->service?->name}\" " . ($this->assignmentId ? 'updated' : 'assigned') . " on SIM {$sim->slot} of phone \"{$this->agent->nickname}\"");

        $this->resetAssignForm();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Wallet saved']);
    }

    /**
     * A wallet we no longer have on this SIM. With history (transactions, balance checks …) it is
     * only marked removed: the history stays, it is no longer our own number, its PIN is dropped.
     * Without any (added by mistake) it is deleted.
     */
    public function removeAssignment(int $assignmentId): void
    {
        $this->authorizeManage();
        $assignment = $this->assignment($assignmentId);
        $kept = $assignment->hasHistory();
        $kept ? $assignment->markRemoved(auth()->user()) : $assignment->delete();

        activity('agents')->causedBy(auth()->user())->event($kept ? 'updated' : 'deleted')
            ->log("Service \"{$assignment->service?->name}\" removed from SIM {$assignment->sim?->slot} of phone \"{$this->agent->nickname}\"" . ($kept ? ' (history kept, no longer our own number)' : ''));

        if ($this->assignmentId === $assignmentId) {
            $this->resetAssignForm();
        }
        $this->dispatch('toast', ['type' => 'success', 'message' => $kept ? 'Wallet removed. Its history is kept (Add back any time).' : 'Wallet removed']);
    }

    /** The SIM is ours again: the removed wallet comes back (off), then staff set the PIN and turn it on. */
    public function addBackAssignment(int $assignmentId): void
    {
        $this->authorizeManage();
        $assignment = $this->assignment($assignmentId, withRemoved: true);
        if (! $assignment->isRemoved()) {
            return;
        }
        if (AgentSimService::where('service_id', $assignment->service_id)->where('agent_sim_id', '!=', $assignment->agent_sim_id)
            ->get()->contains(fn ($a) => AgentSimService::numberTail($a->account_number ?: $a->sim?->msisdn) === AgentSimService::numberTail($assignment->account_number ?: $assignment->sim?->msisdn))) {
            $this->dispatch('toast', ['type' => 'warning', 'message' => 'Another SIM has this wallet number now. Remove that one first.']);

            return;
        }
        $assignment->addBack();
        if ($assignment->sim && ! $assignment->sim->is_active) {
            $assignment->sim->update(['is_active' => true]);
        }
        activity('agents')->causedBy(auth()->user())->event('updated')
            ->log("Service \"{$assignment->service?->name}\" added back on SIM {$assignment->sim?->slot} of phone \"{$this->agent->nickname}\"");

        $this->servicesSimId = $assignment->agent_sim_id;
        $this->servicesModal = true;
        $this->editAssignment($assignment->id);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Added back. Set the PIN and turn it on.']);
    }

    protected function assignment(int $id, bool $withRemoved = false): AgentSimService
    {
        return ($withRemoved ? AgentSimService::withRemoved() : AgentSimService::query())->whereKey($id)
            ->whereIn('agent_sim_id', $this->agent->sims()->select('id'))
            ->firstOrFail();
    }

    public function render(): mixed
    {
        $this->agent->refresh()->load(['device', 'user:id,name,email', 'decidedBy:id,name', 'sims.serviceAssignments.service']);
        $removed = AgentSimService::withRemoved()->with('service:id,name')->whereNotNull('removed_at')
            ->whereIn('agent_sim_id', $this->agent->sims->pluck('id'))->latest('removed_at')->get()->groupBy('agent_sim_id');

        $smsSim = $this->smsSimId ? $this->agent->sims->firstWhere('id', $this->smsSimId) : null;
        $servicesSim = $this->servicesSimId ? $this->agent->sims->firstWhere('id', $this->servicesSimId) : null;

        $selectedService = ctype_digit($this->assignServiceId) ? Service::find((int) $this->assignServiceId) : null;

        return view('livewire.admin.agents.agent-detail', [
            'selectedService' => $selectedService,
            'limitsOf' => (function () {
                $limits = new \App\Services\Routing\AccountLimits();

                return fn (AgentSimService $a) => $limits->summary($a);
            })(),
            'live' => app(\App\Services\Agents\PhoneConnections::class)->isConnected($this->agent->id),
            'sims' => $this->agent->sims,
            'servicesSim' => $servicesSim,
            'removedWallets' => $removed,
            'smsSim' => $smsSim,
            'allServices' => Service::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'code', 'is_active', 'pin_required', 'pin_length']),
            'operators' => self::OPERATORS,
            'messages' => \App\Models\AgentMessage::where('agent_device_id', $this->agent->id)->latest('id')->limit(15)->get(),
        ])->layout('layouts.admin.admin');
    }
}
