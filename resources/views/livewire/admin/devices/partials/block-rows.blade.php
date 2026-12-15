{{-- Block table rows. Expects $blocks; component must have toggleBlock() / deleteBlock(). --}}
@forelse ($blocks as $block)
    @php
        $href = match (true) {
            (bool) $block->ip_address => null,
            $block->blockable_type === (new \App\Models\Device)->getMorphClass() => route('admin.devices.show', $block->blockable_id),
            $block->blockable_type === (new \App\Models\User)->getMorphClass() => route('admin.devices.index', ['userId' => $block->blockable_id]),
            default => null,
        };
    @endphp
    <tr wire:key="block-{{ $block->id }}" class="hover:bg-gray-50/50 transition">
        <td class="px-5 py-3">
            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-mono bg-gray-100 text-gray-600 mr-1">{{ $block->targetType() }}</span>
            @if ($href)
                <a href="{{ $href }}" class="text-sm text-indigo-600 hover:text-indigo-700">{{ $block->targetLabel() }}</a>
            @else
                <span class="text-sm text-gray-800 font-mono">{{ $block->targetLabel() }}</span>
            @endif
        </td>
        <td class="px-5 py-3">
            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium {{ $block->scope === 'full_site' ? 'bg-red-50 text-red-600' : 'bg-amber-50 text-amber-700' }}">{{ $block->scopeLabel() }}</span>
        </td>
        <td class="px-5 py-3 text-sm text-gray-600 max-w-xs truncate" title="{{ $block->reason }}">{{ $block->reason ?? '—' }}</td>
        <td class="px-5 py-3 text-sm text-gray-500">
            {{ $block->blockedBy?->name ?? '—' }}
            <span class="block text-xs text-gray-400">{{ local_time($block->created_at)?->format('d M Y, h:i A') }}</span>
        </td>
        <td class="px-5 py-3 text-sm text-gray-500">{{ $block->expires_at ? local_time($block->expires_at)->format('d M Y, h:i A') : 'Never' }}</td>
        <td class="px-5 py-3">
            @if (! $block->is_active)
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-gray-100 text-gray-500">Disabled</span>
            @elseif ($block->isExpired())
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-gray-100 text-gray-500">Expired</span>
            @else
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-red-50 text-red-600">Active</span>
            @endif
        </td>
        <td class="px-5 py-3">
            @can('device_block.manage')
                <div class="flex items-center justify-end gap-1">
                    <button wire:click="toggleBlock({{ $block->id }})" type="button" title="{{ $block->is_active ? 'Disable' : 'Re-enable' }}"
                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-amber-50 hover:text-amber-600 transition">
                        <i class="bx {{ $block->is_active ? 'bx-lock-open-alt' : 'bx-lock-alt' }} text-lg"></i>
                    </button>
                    <button type="button" title="Delete"
                        @click="Swal.fire({
                            title: 'Remove block?', text: 'The block is deleted and stops applying immediately.',
                            icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Delete'
                        }).then(r => { if (r.isConfirmed) $wire.deleteBlock({{ $block->id }}) })"
                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                        <i class="bx bx-trash text-lg"></i>
                    </button>
                </div>
            @endcan
        </td>
    </tr>
@empty
    <tr>
        <td colspan="7" class="px-5 py-14 text-center">
            <i class="bx bx-block text-4xl text-gray-300"></i>
            <p class="text-sm font-semibold text-gray-700 mt-2">No blocks</p>
        </td>
    </tr>
@endforelse
