<?php

namespace App\Livewire\Admin\Devices;

use App\Models\Block;
use App\Models\Device;
use App\Models\User;
use App\Services\BlockService;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Admin → Devices: every tracked browser, with trust / block / delete. */
class DeviceList extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $filterType = '';

    /** '' | active | inactive | trusted | blocked | signed_in | guest */
    #[Url(except: '')]
    public string $filterStatus = '';

    #[Url(except: '')]
    public string $userId = '';

    public function updating($property): void
    {
        $this->resetPage();
    }

    public function toggleTrusted(int $id): void
    {
        abort_unless(auth()->user()->can('device.manage'), 403);
        $device = Device::findOrFail($id);
        $device->update(['is_trusted' => ! $device->is_trusted]);

        activity('devices')->causedBy(auth()->user())->performedOn($device)->event('updated')
            ->log(($device->is_trusted ? 'Trusted' : 'Untrusted') . " device #{$device->id}");

        $this->dispatch('toast', ['type' => 'success', 'message' => $device->is_trusted ? 'Device marked as trusted' : 'Device no longer trusted']);
    }

    public function toggleBlocked(int $id, BlockService $blocks): void
    {
        abort_unless(auth()->user()->can('device_block.manage'), 403);

        try {
            $blocked = $blocks->toggleFullSite(Device::findOrFail($id));
        } catch (InvalidArgumentException $e) {
            $this->dispatch('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return;
        }

        $this->dispatch('toast', ['type' => 'success', 'message' => $blocked ? 'Device blocked from the website' : 'Device unblocked']);
    }

    public function deleteDevice(int $id): void
    {
        abort_unless(auth()->user()->can('device.manage'), 403);
        $device = Device::findOrFail($id);
        $device->blocks()->delete();
        $device->delete();

        activity('devices')->causedBy(auth()->user())->event('deleted')->log("Removed device #{$id}");
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Device removed']);
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('device.view'), 403);

        $activeSince = now()->subMinutes((int) config('devices.active_minutes', 5));
        $search = trim($this->search);

        $devices = Device::query()
            ->with('user:id,name,email')
            ->withExists(['activeBlocks as is_blocked' => fn ($q) => $q->forScope(Block::SCOPE_FULL_SITE)])
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('device_brand', 'like', "%{$search}%")
                ->orWhere('device_model', 'like', "%{$search}%")
                ->orWhere('operating_system', 'like', "%{$search}%")
                ->orWhere('browser', 'like', "%{$search}%")
                ->orWhere('ip_address', 'like', "%{$search}%")
                ->orWhere('fingerprint', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
            ))
            ->when($this->filterType !== '', fn ($q) => $q->where('device_type', $this->filterType))
            ->when(ctype_digit($this->userId), fn ($q) => $q->where('user_id', (int) $this->userId))
            ->when($this->filterStatus === 'active', fn ($q) => $q->where('last_active_at', '>=', $activeSince))
            ->when($this->filterStatus === 'inactive', fn ($q) => $q->where(fn ($s) => $s->whereNull('last_active_at')->orWhere('last_active_at', '<', $activeSince)))
            ->when($this->filterStatus === 'trusted', fn ($q) => $q->where('is_trusted', true))
            ->when($this->filterStatus === 'blocked', fn ($q) => $q->whereHas('activeBlocks', fn ($b) => $b->forScope(Block::SCOPE_FULL_SITE)))
            ->when($this->filterStatus === 'signed_in', fn ($q) => $q->whereNotNull('user_id'))
            ->when($this->filterStatus === 'guest', fn ($q) => $q->whereNull('user_id'))
            ->orderByDesc('last_active_at')
            ->paginate(20);

        return view('livewire.admin.devices.device-list', [
            'devices' => $devices,
            'deviceTypes' => Device::distinct()->orderBy('device_type')->pluck('device_type'),
            'filterUser' => ctype_digit($this->userId) ? User::find((int) $this->userId) : null,
            'totalCount' => Device::count(),
            'activeCount' => Device::where('last_active_at', '>=', $activeSince)->count(),
            'signedInCount' => Device::whereNotNull('user_id')->count(),
            'trustedCount' => Device::where('is_trusted', true)->count(),
            'blockedCount' => Device::whereHas('activeBlocks', fn ($q) => $q->forScope(Block::SCOPE_FULL_SITE))->count(),
        ])->layout('layouts.admin.admin');
    }
}
