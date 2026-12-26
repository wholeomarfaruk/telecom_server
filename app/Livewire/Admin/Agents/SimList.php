<?php

namespace App\Livewire\Admin\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Services\Agents\PhoneConnections;
use App\Sms\Drivers\ShopPhoneDriver;
use App\Sms\DTO\SmsMessage;
use App\Sms\SmsManager;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Admin → Phones → All SIMs: every SIM of every phone, its wallets and balances. */
class SimList extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $phone = '';

    #[Url(except: '')]
    public string $operator = '';

    /** '' | ready | problem | sms */
    #[Url(except: '')]
    public string $filter = '';

    // Send SMS
    public bool $smsModal = false;
    public ?int $smsSimId = null;
    public string $smsTo = '';
    public string $smsText = '';

    public function updating($property): void
    {
        if (in_array($property, ['search', 'phone', 'operator', 'filter'], true)) {
            $this->resetPage();
        }
    }

    protected function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('agent.manage'), 403);
    }

    public function toggleSms(int $id): void
    {
        $this->authorizeManage();
        $sim = AgentSim::findOrFail($id);
        $sim->update(['sms_enabled' => ! $sim->sms_enabled]);
        $this->dispatch('toast', ['type' => 'success', 'message' => "SMS from {$sim->msisdn} " . ($sim->sms_enabled ? 'on' : 'off')]);
    }

    public function toggleActive(int $id): void
    {
        $this->authorizeManage();
        $sim = AgentSim::findOrFail($id);
        $sim->update(['is_active' => ! $sim->is_active]);
        $this->dispatch('toast', ['type' => 'success', 'message' => "SIM {$sim->msisdn} " . ($sim->is_active ? 'enabled' : 'disabled')]);
    }

    public function openSms(int $id): void
    {
        $this->authorizeManage();
        $this->resetValidation();
        $this->smsSimId = AgentSim::findOrFail($id)->id;
        $this->smsModal = true;
    }

    public function sendSms(): void
    {
        $this->authorizeManage();
        $this->validate([
            'smsTo' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{6,20}$/'],
            'smsText' => 'required|string|max:1000',
        ], [], ['smsTo' => 'number', 'smsText' => 'message']);

        $sim = AgentSim::findOrFail($this->smsSimId);
        $response = app(SmsManager::class)->sendNow(
            new SmsMessage($this->smsTo, $this->smsText, context: 'manual', meta: ['agent_sim_id' => $sim->id]),
            ShopPhoneDriver::KEY,
        );

        if (! $response->success) {
            $this->addError('smsTo', $response->errorMessage);

            return;
        }

        $this->reset(['smsModal', 'smsTo', 'smsText']);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'SMS sent to the phone — waiting for it to send']);
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('agent.view'), 403);

        $search = trim($this->search);
        $live = app(PhoneConnections::class)->connectedIds();

        $sims = AgentSim::query()->onPhones()
            ->with(['agentDevice:id,nickname,status,device_id', 'serviceAssignments.service:id,name,logo_id,pin_required'])
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('msisdn', 'like', "%{$search}%")
                ->orWhere('reported_msisdn', 'like', "%{$search}%")
                ->orWhere('label', 'like', "%{$search}%")))
            ->when(ctype_digit($this->phone), fn ($q) => $q->where('agent_device_id', (int) $this->phone))
            ->when($this->operator !== '', fn ($q) => $q->where('operator', $this->operator))
            ->when($this->filter === 'ready', fn ($q) => $q->where('is_active', true)->where('match_status', AgentSim::MATCHED)
                ->whereHas('agentDevice', fn ($a) => $a->where('status', AgentDevice::APPROVED)))
            ->when($this->filter === 'problem', fn ($q) => $q->where(fn ($s) => $s->where('is_active', false)->orWhere('match_status', '!=', AgentSim::MATCHED)))
            ->when($this->filter === 'sms', fn ($q) => $q->where('sms_enabled', true))
            ->orderBy('agent_device_id')->orderBy('slot')
            ->paginate(30);

        return view('livewire.admin.agents.sim-list', [
            'sims' => $sims,
            'live' => $live,
            'phones' => AgentDevice::orderBy('nickname')->get(['id', 'nickname']),
            'operators' => AgentDetail::OPERATORS,
            'smsSim' => $this->smsSimId ? AgentSim::with('agentDevice:id,nickname')->find($this->smsSimId) : null,
            'stats' => [
                ['All SIMs', AgentSim::onPhones()->count(), 'text-gray-800', ''],
                ['Ready', AgentSim::onPhones()->where('is_active', true)->where('match_status', AgentSim::MATCHED)->whereHas('agentDevice', fn ($a) => $a->where('status', AgentDevice::APPROVED))->count(), 'text-emerald-600', 'ready'],
                ['Problem', AgentSim::onPhones()->where(fn ($s) => $s->where('is_active', false)->orWhere('match_status', '!=', AgentSim::MATCHED))->count(), 'text-red-500', 'problem'],
                ['SMS on', AgentSim::onPhones()->where('sms_enabled', true)->count(), 'text-sky-600', 'sms'],
            ],
        ])->layout('layouts.admin.admin');
    }
}
