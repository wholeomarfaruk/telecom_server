<?php

namespace App\Livewire\Admin\Devices;

use App\Models\DeviceApproval;
use App\Services\Devices\DeviceApprovalService;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Admin → Devices → Access Requests: approve which device each user may sign in from. */
class AccessRequests extends Component
{
    use WithPagination;

    #[Url(except: 'pending')]
    public string $status = 'pending';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $source = '';

    public function updating($property): void
    {
        $this->resetPage();
    }

    public function approve(int $id, ?string $note = null): void
    {
        $this->decide($id, fn ($approval) => app(DeviceApprovalService::class)->approve($approval, auth()->user(), $note), 'Device approved');
    }

    /** The browser the admin is using now: refusing it would lock them out. */
    protected function notThisBrowser(int $id): bool
    {
        $here = request()->attributes->get('device');
        if ($here && DeviceApproval::whereKey($id)->where('device_id', $here->id)->exists()) {
            $this->dispatch('toast', ['type' => 'error', 'message' => 'You are using this device now. Do it from another approved device.']);

            return false;
        }

        return true;
    }

    public function reject(int $id, ?string $note = null): void
    {
        if (! $this->notThisBrowser($id)) {
            return;
        }
        $this->decide($id, fn ($approval) => app(DeviceApprovalService::class)->reject($approval, auth()->user(), $note), 'Request rejected');
    }

    public function revoke(int $id, ?string $note = null): void
    {
        if (! $this->notThisBrowser($id)) {
            return;
        }
        $this->decide($id, fn ($approval) => app(DeviceApprovalService::class)->revoke($approval, auth()->user(), $note), 'Access revoked — the device is signed out');
    }

    public function toggleRequired(): void
    {
        $approvals = app(DeviceApprovalService::class);
        abort_unless(auth()->user()->can('device_access.manage'), 403);

        $enabled = ! $approvals->enabled();
        if ($enabled && ($here = request()->attributes->get('device'))) {
            $approvals->approveBrowser($here, auth()->user(), request()->ip(), 'Turned approval on from here');
        }
        $approvals->setEnabled($enabled);

        activity('devices')->causedBy(auth()->user())->event('updated')
            ->log('Device approval ' . ($enabled ? 'required' : 'turned off'));

        $this->dispatch('toast', ['type' => $enabled ? 'success' : 'warning', 'message' => $enabled
            ? 'On: only approved devices can open the site'
            : 'Device approval turned off — any device can open the site']);
    }

    protected function decide(int $id, \Closure $action, string $message): void
    {
        abort_unless(auth()->user()->can('device_access.manage'), 403);

        $action(DeviceApproval::with('user')->findOrFail($id));
        $this->dispatch('toast', ['type' => 'success', 'message' => $message]);
    }

    public function render(DeviceApprovalService $approvals): mixed
    {
        abort_unless(auth()->user()->can('device_access.view'), 403);

        $search = trim($this->search);
        $status = in_array($this->status, DeviceApproval::STATUSES, true) ? $this->status : 'pending';

        $requests = DeviceApproval::query()
            ->with(['user:id,name,email', 'device.user:id,name', 'decidedBy:id,name'])
            ->where('status', $status)
            ->when(in_array($this->source, ['web', 'app'], true), fn ($q) => $q->where('source', $this->source))
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('request_ip', 'like', "%{$search}%")
                ->orWhere('request_meta->name', 'like', "%{$search}%")
                ->when(ctype_digit(ltrim($search, '#')), fn ($q) => $q->orWhere('id', (int) ltrim($search, '#')))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                ->orWhereHas('device', fn ($d) => $d->where('device_brand', 'like', "%{$search}%")
                    ->orWhere('device_model', 'like', "%{$search}%")
                    ->orWhere('browser', 'like', "%{$search}%")
                    ->orWhere('operating_system', 'like', "%{$search}%"))
            ))
            ->orderByDesc($status === 'pending' ? 'last_requested_at' : 'decided_at')
            ->paginate(20);

        return view('livewire.admin.devices.access-requests', [
            'requests' => $requests,
            'counts' => DeviceApproval::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'required' => $approvals->enabled(),
        ])->layout('layouts.admin.admin');
    }
}
