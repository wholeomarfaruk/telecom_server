<div>
    @if ($shops->count() > 1)
        <div x-data="{ open: false }" class="relative">
            <button @click="open = !open" @click.outside="open = false" type="button" title="Shop"
                class="flex items-center gap-1.5 h-9 px-2.5 rounded-lg border text-sm transition {{ $current ? 'border-indigo-200 bg-indigo-50 text-indigo-700' : 'border-amber-200 bg-amber-50 text-amber-700' }}">
                <i class="bx bx-store text-base"></i>
                <span class="max-w-[8rem] truncate font-medium">{{ $current?->name ?? 'All shops' }}</span>
                <i class="bx bx-chevron-down text-gray-400"></i>
            </button>
            <div x-cloak x-show="open" x-transition class="absolute right-0 mt-2 w-56 bg-white border border-gray-200 rounded-lg shadow-lg overflow-hidden z-50 py-1">
                @if ($canAll)
                    <button type="button" wire:click="choose('all')" class="w-full flex items-center justify-between px-4 py-2 text-sm text-left hover:bg-gray-50 {{ $current ? 'text-gray-600' : 'text-indigo-600 font-medium' }}">
                        All shops <span class="text-xs text-gray-400">view only</span>
                    </button>
                    <div class="border-t border-gray-100 my-1"></div>
                @endif
                @foreach ($shops as $s)
                    <button type="button" wire:click="choose('{{ $s->id }}')" class="w-full flex items-center justify-between px-4 py-2 text-sm text-left hover:bg-gray-50 {{ $current?->id === $s->id ? 'text-indigo-600 font-medium' : 'text-gray-600' }}">
                        <span class="truncate">{{ $s->name }}</span>
                        <span class="text-xs text-gray-400 font-mono">{{ $s->code }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    @endif
</div>
