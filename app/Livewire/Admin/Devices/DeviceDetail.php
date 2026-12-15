<?php

namespace App\Livewire\Admin\Devices;

use App\Models\Block;
use App\Models\Device;
use App\Services\BlockService;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Admin → Devices → one device: info, IP history, visits, blocks. */
class DeviceDetail extends Component
{
    use WithPagination;

    public int $deviceId;

    /** info | ips | visits | blocks */
    #[Url]
    public string $tab = 'info';

    public bool $blockModal = false;
    /** device | ip | user */
    public string $blockTarget = 'device';
    public string $blockIp = '';
    public string $blockScope = Block::SCOPE_FULL_SITE;
    public string $blockReason = '';
    public string $blockExpiresAt = '';

    public function mount(Device $device): void
    {
        abort_unless(auth()->user()->can('device.view'), 403);
        $this->deviceId = $device->id;
    }

    public function updatingTab(): void
    {
        $this->resetPage('ipsPage');
        $this->resetPage('visitsPage');
    }

    public function openBlockModal(string $target = 'device', string $ip = ''): void
    {
        abort_unless(auth()->user()->can('device_block.manage'), 403);
        $this->resetValidation();
        $this->reset(['blockReason', 'blockExpiresAt']);
        $this->blockTarget = in_array($target, ['device', 'ip', 'user'], true) ? $target : 'device';
        $this->blockIp = $ip;
        $this->blockScope = Block::SCOPE_FULL_SITE;
        $this->blockModal = true;
    }

    public function createBlock(BlockService $blocks): void
    {
        abort_unless(auth()->user()->can('device_block.manage'), 403);
        $device = Device::with('user')->findOrFail($this->deviceId);

        $this->validate([
            'blockTarget' => ['required', Rule::in(['device', 'ip', 'user'])],
            'blockIp' => ['required_if:blockTarget,ip', 'nullable', 'ip'],
            'blockScope' => ['required', Rule::in(Block::SCOPES)],
            'blockReason' => 'nullable|string|max:500',
            'blockExpiresAt' => 'nullable|date|after:now',
        ]);

        $target = match ($this->blockTarget) {
            'ip' => $this->blockIp,
            'user' => $device->user,
            default => $device,
        };

        if ($target === null) {
            $this->addError('blockTarget', 'This device has no signed-in user.');

            return;
        }

        try {
            $blocks->create($target, $this->blockScope, $this->blockReason, $this->blockExpiresAt ?: null);
        } catch (InvalidArgumentException $e) {
            $this->addError('blockTarget', $e->getMessage());

            return;
        }

        $this->blockModal = false;
        $this->tab = 'blocks';
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Block created']);
    }

    public function toggleBlock(int $blockId, BlockService $blocks): void
    {
        abort_unless(auth()->user()->can('device_block.manage'), 403);

        try {
            $block = $blocks->toggle(Block::findOrFail($blockId));
        } catch (InvalidArgumentException $e) {
            $this->dispatch('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return;
        }

        $this->dispatch('toast', ['type' => 'success', 'message' => $block->is_active ? 'Block enabled' : 'Block disabled']);
    }

    public function deleteBlock(int $blockId, BlockService $blocks): void
    {
        abort_unless(auth()->user()->can('device_block.manage'), 403);
        $blocks->delete(Block::findOrFail($blockId));
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Block removed']);
    }

    public function toggleTrusted(): void
    {
        abort_unless(auth()->user()->can('device.manage'), 403);
        $device = Device::findOrFail($this->deviceId);
        $device->update(['is_trusted' => ! $device->is_trusted]);
        $this->dispatch('toast', ['type' => 'success', 'message' => $device->is_trusted ? 'Device marked as trusted' : 'Device no longer trusted']);
    }

    public function render(): mixed
    {
        $device = Device::with('user:id,name,email')->findOrFail($this->deviceId);

        // Blocks relevant to this device: on the device, its user, or any IP it used.
        $blocks = $this->tab === 'blocks'
            ? Block::with(['blockedBy:id,name', 'blockable'])
                ->where(fn ($q) => $q
                    ->where(fn ($d) => $d->where('blockable_type', $device->getMorphClass())->where('blockable_id', $device->id))
                    ->when($device->user_id, fn ($w) => $w->orWhere(fn ($u) => $u->where('blockable_type', $device->user->getMorphClass())->where('blockable_id', $device->user_id)))
                    ->orWhereIn('ip_address', $device->ipAddresses()->select('ip_address')))
                ->orderByDesc('id')
                ->get()
            : null;

        return view('livewire.admin.devices.device-detail', [
            'device' => $device,
            'ipAddresses' => $this->tab === 'ips' ? $device->ipAddresses()->orderByDesc('last_seen_at')->paginate(20, pageName: 'ipsPage') : null,
            'visits' => $this->tab === 'visits' ? $device->visits()->latest('id')->paginate(25, pageName: 'visitsPage') : null,
            'blocks' => $blocks,
            'isBlocked' => $device->hasActiveBlock(Block::SCOPE_FULL_SITE),
            'counts' => [
                'ips' => $device->ipAddresses()->count(),
                'visits' => $device->visits()->count(),
            ],
            'scopeOptions' => Block::scopeOptions(),
        ])->layout('layouts.admin.admin');
    }
}
