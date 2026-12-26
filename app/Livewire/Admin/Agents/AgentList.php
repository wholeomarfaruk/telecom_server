<?php

namespace App\Livewire\Admin\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\PhonePairing;
use App\Models\User;
use App\Services\Agents\AgentRegistrationService;
use App\Services\Agents\PairingDenied;
use App\Services\Agents\PhonePairingService;
use App\Support\AuthPanel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Admin → Agents: Android phones registered to run actions (gate 2). */
class AgentList extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $search = '';

    // ── QR pairing (sign a phone in without email + password) ──────────
    public bool $pairModal = false;
    public ?int $pairUserId = null;        // the account the phone signs in as (a work account, or the admin's own)
    public bool $pairServicePhone = true;  // runs jobs → approved as a service phone too
    public string $pairServer = '';        // the address phones can reach, put in the QR

    #[Locked]
    public ?int $pairingId = null;

    #[Locked]
    public string $pairCode = '';          // only while this modal is open; the server keeps its hash

    public function updating($property): void
    {
        if (! str_starts_with((string) $property, 'pair')) {
            $this->resetPage();
        }
    }

    public function openPair(): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);

        $this->reset(['pairingId', 'pairCode', 'pairServicePhone']);
        $this->resetErrorBag();
        $this->pairUserId = auth()->id();
        $this->pairServer = (string) config('agents.pairing.server_url');
        $this->pairModal = true;
    }

    public function createPair(PhonePairingService $pairings): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);

        $this->validate([
            'pairUserId' => ['required', 'integer', Rule::in($this->pairUsers()->pluck('id')->all())],
            'pairServer' => ['required', 'url:http,https', 'max:200'],
        ], [], ['pairUserId' => 'account', 'pairServer' => 'server address']);

        [$pairing, $code] = $pairings->create(auth()->user(), User::findOrFail($this->pairUserId), $this->pairServicePhone);
        $this->pairingId = $pairing->id;
        $this->pairCode = $code;
    }

    public function approvePairing(int $id, PhonePairingService $pairings): void
    {
        $this->decidePairing($id, fn (PhonePairing $p) => $pairings->approve($p, auth()->user()), 'Phone approved — it signs in now');
    }

    public function rejectPairing(int $id, PhonePairingService $pairings): void
    {
        $this->decidePairing($id, fn (PhonePairing $p) => $pairings->reject($p, auth()->user()), 'Phone rejected');
    }

    public function closePair(): void
    {
        $this->reset(['pairModal', 'pairingId', 'pairCode']);
    }

    protected function decidePairing(int $id, \Closure $decide, string $message): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);

        try {
            $decide(PhonePairing::findOrFail($id));
            $this->dispatch('toast', ['type' => 'success', 'message' => $message]);
        } catch (PairingDenied $e) {
            $this->dispatch('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        }
    }

    /** Accounts a phone may sign in as: staff with the admin panel (the admin's own included). */
    protected function pairUsers(): Collection
    {
        return User::query()
            ->where(fn ($q) => $q->whereHas('panels', fn ($p) => $p->where('slug', AuthPanel::ADMIN))
                ->orWhereHas('roles', fn ($r) => $r->where('name', 'superadmin')))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
    }

    protected function qrSvg(string $payload): string
    {
        $renderer = new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd());

        return (new Writer($renderer))->writeString($payload);
    }

    /** "Pause jobs" / "Resume jobs" on a phone (a work phone or an admin's own). */
    public function toggleJobsPaused(int $id): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);

        $agent = AgentDevice::findOrFail($id);
        $paused = ! $agent->jobsPaused();
        app(AgentRegistrationService::class)->setJobsPaused($agent, $paused, auth()->user());
        $this->dispatch('toast', ['type' => 'success', 'message' => $paused ? "Jobs paused on {$agent->nickname}" : "Jobs resumed on {$agent->nickname}"]);
    }

    public function approve(int $id): void
    {
        $this->decide($id, 'approve', 'Phone approved');
    }

    public function reject(int $id, ?string $note = null): void
    {
        $this->decide($id, 'reject', 'Phone rejected', $note);
    }

    public function disable(int $id, ?string $note = null): void
    {
        $this->decide($id, 'disable', 'Phone disabled', $note);
    }

    public function delete(int $id): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);

        $agent = AgentDevice::findOrFail($id);
        try {
            app(AgentRegistrationService::class)->delete($agent, auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', ['type' => 'warning', 'message' => $e->getMessage()]);

            return;
        }
        $this->dispatch('toast', ['type' => 'success', 'message' => "\"{$agent->nickname}\" deleted. Its history is kept."]);
    }

    public function restore(int $id): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);

        $agent = AgentDevice::onlyTrashed()->findOrFail($id);
        app(AgentRegistrationService::class)->restore($agent, auth()->user());
        $this->dispatch('toast', ['type' => 'success', 'message' => "\"{$agent->nickname}\" is back. Approve it, then add its wallets back."]);
    }

    /** What the admin must know before deleting: the wallets that go with it. */
    public static function deleteWarning(AgentDevice $agent): string
    {
        $wallets = $agent->sims->flatMap(fn ($sim) => $sim->serviceAssignments
            ->map(fn ($a) => $a->service?->name . ' ' . ($a->account_number ?: $sim->msisdn) . ($a->balance > 0 ? ' (৳' . number_format((float) $a->balance, 2) . ')' : '')));

        return ($wallets->isEmpty() ? '' : 'Wallets still on it: ' . $wallets->implode(', ') . '. They leave the lists and balances and their PINs are dropped. SIM now in another phone? Add it there first. ')
            . 'The app on it is signed out. SMS and transactions stay. You can restore it from the "Deleted" filter.';
    }

    protected function decide(int $id, string $method, string $message, ?string $note = null): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);

        app(AgentRegistrationService::class)->{$method}(AgentDevice::findOrFail($id), auth()->user(), $note);
        $this->dispatch('toast', ['type' => 'success', 'message' => $message]);
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('agent.view'), 403);

        $search = trim($this->search);
        $onlineSince = now()->subSeconds((int) config('agents.online_seconds', 120));

        $agents = AgentDevice::query()
            ->with(['device', 'user:id,name,email', 'sims.serviceAssignments.service:id,name', 'jobsPausedBy:id,name'])
            ->when($this->status === 'deleted', fn ($q) => $q->onlyTrashed())
            ->when(in_array($this->status, AgentDevice::STATUSES, true), fn ($q) => $q->where('status', $this->status))
            ->when($this->status === 'online', fn ($q) => $q->where('last_seen_at', '>=', $onlineSince))
            ->when($this->status === 'alerts', fn ($q) => $q->whereHas('sims', fn ($s) => $s->whereIn('match_status', AgentSim::ALERT_STATUSES)))
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('nickname', 'like', "%{$search}%")
                ->orWhereHas('sims', fn ($sim) => $sim->where('msisdn', 'like', "%{$search}%")->orWhere('reported_msisdn', 'like', "%{$search}%"))
                ->orWhereHas('device', fn ($d) => $d->where('device_brand', 'like', "%{$search}%")->orWhere('device_model', 'like', "%{$search}%"))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%"))
            ))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderByDesc('last_seen_at')
            ->paginate(20);

        $pairing = $this->pairModal && $this->pairingId ? PhonePairing::with('user:id,name,email')->find($this->pairingId) : null;

        return view('livewire.admin.agents.agent-list', [
            'agents' => $agents,
            'pairing' => $pairing,
            'pairQr' => $pairing && $pairing->status === PhonePairing::OPEN && ! $pairing->isExpired() && $this->pairCode !== ''
                ? $this->qrSvg(app(PhonePairingService::class)->payload($this->pairCode, $this->pairServer))
                : null,
            'pairUsers' => $this->pairModal ? $this->pairUsers() : collect(),
            'awaitingPairings' => PhonePairing::awaiting()->with(['user:id,name', 'creator:id,name'])->latest('scanned_at')->get(),
            'connectedIds' => app(\App\Services\Agents\PhoneConnections::class)->connectedIds(),
            'stats' => [
                ['Pending', AgentDevice::where('status', AgentDevice::PENDING)->count(), 'text-amber-600', 'pending'],
                ['Approved', AgentDevice::where('status', AgentDevice::APPROVED)->count(), 'text-emerald-600', 'approved'],
                ['Online', AgentDevice::where('last_seen_at', '>=', $onlineSince)->count(), 'text-indigo-600', 'online'],
                ['SIM alerts', AgentDevice::whereHas('sims', fn ($s) => $s->whereIn('match_status', AgentSim::ALERT_STATUSES))->count(), 'text-red-500', 'alerts'],
            ],
        ])->layout('layouts.admin.admin');
    }
}
