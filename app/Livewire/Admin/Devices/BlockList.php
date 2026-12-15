<?php

namespace App\Livewire\Admin\Devices;

use App\Models\Block;
use App\Models\Device;
use App\Models\User;
use App\Services\BlockService;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Admin → Devices → Blocks: every IP / device / user block, and new ones. */
class BlockList extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $filterScope = '';

    /** '' | ip | device | user */
    #[Url(except: '')]
    public string $filterType = '';

    /** '' | active | disabled | expired */
    #[Url(except: '')]
    public string $filterStatus = '';

    // Add-block form
    public bool $createModal = false;
    public string $newTarget = 'ip';     // ip | user | device
    public string $newValue = '';        // IP, user email, or device id
    public string $newScope = Block::SCOPE_FULL_SITE;
    public string $newReason = '';
    public string $newExpiresAt = '';

    public function updating($property): void
    {
        if (str_starts_with($property, 'filter') || $property === 'search') {
            $this->resetPage();
        }
    }

    public function openCreate(): void
    {
        abort_unless(auth()->user()->can('device_block.manage'), 403);
        $this->resetValidation();
        $this->reset(['newTarget', 'newValue', 'newScope', 'newReason', 'newExpiresAt']);
        $this->createModal = true;
    }

    public function createBlock(BlockService $blocks): void
    {
        abort_unless(auth()->user()->can('device_block.manage'), 403);

        $this->validate([
            'newTarget' => ['required', Rule::in(['ip', 'user', 'device'])],
            'newValue' => ['required', 'string', 'max:255'],
            'newScope' => ['required', Rule::in(Block::SCOPES)],
            'newReason' => 'nullable|string|max:500',
            'newExpiresAt' => 'nullable|date|after:now',
        ], [], ['newValue' => match ($this->newTarget) { 'user' => 'user email', 'device' => 'device ID', default => 'IP address' }]);

        $target = match ($this->newTarget) {
            'user' => User::where('email', trim($this->newValue))->first(),
            'device' => ctype_digit(trim($this->newValue)) ? Device::find((int) trim($this->newValue)) : null,
            default => trim($this->newValue),
        };

        if ($target === null) {
            $this->addError('newValue', $this->newTarget === 'user' ? 'No user with that email.' : 'No device with that ID.');

            return;
        }

        try {
            $blocks->create($target, $this->newScope, $this->newReason, $this->newExpiresAt ?: null);
        } catch (InvalidArgumentException $e) {
            $this->addError('newValue', $e->getMessage());

            return;
        }

        $this->createModal = false;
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

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('device_block.view'), 403);
        $search = trim($this->search);

        $blocks = Block::query()
            ->with(['blockable', 'blockedBy:id,name'])
            ->when($this->filterScope !== '', fn ($q) => $q->where('scope', $this->filterScope))
            ->when($this->filterType === 'ip', fn ($q) => $q->whereNotNull('ip_address'))
            ->when($this->filterType === 'device', fn ($q) => $q->where('blockable_type', (new Device)->getMorphClass()))
            ->when($this->filterType === 'user', fn ($q) => $q->where('blockable_type', (new User)->getMorphClass()))
            ->when($this->filterStatus === 'active', fn ($q) => $q->applicable())
            ->when($this->filterStatus === 'disabled', fn ($q) => $q->where('is_active', false))
            ->when($this->filterStatus === 'expired', fn ($q) => $q->where('is_active', true)->whereNotNull('expires_at')->where('expires_at', '<=', now()))
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('ip_address', 'like', "%{$search}%")->orWhere('reason', 'like', "%{$search}%")))
            ->orderByDesc('id')
            ->paginate(20);

        return view('livewire.admin.devices.block-list', [
            'blocks' => $blocks,
            'totalCount' => Block::count(),
            'activeCount' => Block::applicable()->count(),
            'fullSiteCount' => Block::applicable()->forScope(Block::SCOPE_FULL_SITE)->count(),
            'scopeOptions' => Block::scopeOptions(),
        ])->layout('layouts.admin.admin');
    }
}
