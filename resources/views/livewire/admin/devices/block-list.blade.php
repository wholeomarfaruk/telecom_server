@php $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500'; @endphp
<div x-data x-init="$store.pageName = { name: 'Blocks', slug: 'devices-blocks' }">

    <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
        <div class="grid grid-cols-3 gap-3 flex-1 max-w-xl">
            @foreach ([['Total blocks', $totalCount, 'text-gray-800'], ['Active', $activeCount, 'text-red-600'], ['Full site', $fullSiteCount, 'text-red-600']] as [$label, $value, $color])
                <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                    <p class="text-xs text-gray-400">{{ $label }}</p>
                    <p class="text-xl font-semibold mt-0.5 {{ $color }}">{{ number_format($value) }}</p>
                </div>
            @endforeach
        </div>
        @can('device_block.manage')
            <button wire:click="openCreate" type="button"
                class="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-white bg-red-600 rounded-xl hover:bg-red-700 transition shadow-sm">
                <i class="bx bx-block"></i> Add block
            </button>
        @endcan
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="relative flex-1 min-w-[200px]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Search IP or reason…"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            <select wire:model.live="filterType" class="text-sm rounded-lg border border-gray-300 px-3 py-2">
                <option value="">All targets</option>
                <option value="ip">IP address</option>
                <option value="device">Device</option>
                <option value="user">User</option>
            </select>
            <select wire:model.live="filterScope" class="text-sm rounded-lg border border-gray-300 px-3 py-2">
                <option value="">All scopes</option>
                @foreach (\App\Models\Block::SCOPES as $scope)
                    <option value="{{ $scope }}">{{ (new \App\Models\Block(['scope' => $scope]))->scopeLabel() }}</option>
                @endforeach
            </select>
            <select wire:model.live="filterStatus" class="text-sm rounded-lg border border-gray-300 px-3 py-2">
                <option value="">All statuses</option>
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
                <option value="expired">Expired</option>
            </select>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                @include('livewire.admin.devices.partials.block-head')
                <tbody class="divide-y divide-gray-100">
                    @include('livewire.admin.devices.partials.block-rows', ['blocks' => $blocks])
                </tbody>
            </table>
        </div>

        @if ($blocks->hasPages())
            <div class="px-5 py-3 border-t border-gray-100">{{ $blocks->links() }}</div>
        @endif
    </div>

    <p class="mt-3 text-xs text-gray-400">
        Full-site blocks hide the website (404) but never the admin panel. A user block applies on every device that user has signed in on.
        You can't block your own account, device or IP from sign-in / the admin panel.
    </p>

    {{-- Add block --}}
    <div x-cloak x-data="{ open: @entangle('createModal') }" x-show="open" x-transition.opacity
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-lg bg-white rounded-2xl shadow-2xl overflow-hidden" @click.outside="open = false">
            <div class="flex items-center gap-3 px-6 py-4 border-b border-gray-100">
                <span class="w-8 h-8 rounded-lg bg-red-100 text-red-600 flex items-center justify-center"><i class="bx bx-block"></i></span>
                <h2 class="flex-1 text-base font-semibold text-gray-900">Add block</h2>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
            </div>
            <form wire:submit.prevent="createBlock" class="px-6 py-5 space-y-4">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Block a…</label>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (['ip' => 'IP address', 'user' => 'User', 'device' => 'Device'] as $key => $label)
                            <button type="button" wire:click="$set('newTarget', '{{ $key }}')"
                                class="px-3 py-2 text-xs font-medium rounded-lg border transition {{ $newTarget === $key ? 'border-red-500 bg-red-50 text-red-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">
                        {{ ['ip' => 'IP address', 'user' => 'User email', 'device' => 'Device ID'][$newTarget] }}
                    </label>
                    <input wire:model="newValue" type="{{ $newTarget === 'user' ? 'email' : 'text' }}" class="{{ $input }} {{ $newTarget === 'user' ? '' : 'font-mono' }}"
                        placeholder="{{ ['ip' => '203.0.113.5', 'user' => 'name@example.com', 'device' => '42'][$newTarget] }}">
                    @error('newValue') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Scope</label>
                    <select wire:model="newScope" class="{{ $input }}">
                        @foreach ($scopeOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Reason <span class="text-gray-400">(internal)</span></label>
                    <textarea wire:model="newReason" rows="2" class="{{ $input }}"></textarea>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Expires <span class="text-gray-400">(empty = permanent)</span></label>
                    <input wire:model="newExpiresAt" type="datetime-local" class="{{ $input }}">
                    @error('newExpiresAt') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                    <button @click="open = false" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700">Create block</button>
                </div>
            </form>
        </div>
    </div>
</div>
