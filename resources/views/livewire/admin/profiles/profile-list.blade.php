@php use App\Support\ProfileTypeAppearance as Look; @endphp
<div x-data x-init="$store.pageName = { name: @js($currentType ? $currentType->pluralLabel() : 'All Profiles'), slug: 'profiles' }">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-end gap-2 mb-6">
        @can('profile_type.view')
            <a href="{{ route('admin.profiles.types') }}"
                class="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-50 transition">
                <i class="bx bx-cog text-base"></i> Profile Types
            </a>
        @endcan
        @can('profile.create')
            <a href="{{ route('admin.profiles.create', array_filter(['type' => $currentType?->slug])) }}"
                class="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
                </svg>
                Add {{ $currentType?->name ?? 'Profile' }}
            </a>
        @endcan
    </div>

    {{-- Type tabs --}}
    <div class="flex gap-2 overflow-x-auto pb-1 mb-4 -mx-1 px-1">
        <button type="button" wire:click="setType('')"
            class="shrink-0 inline-flex items-center gap-2 rounded-xl border px-4 py-2 text-sm font-medium transition
                {{ $type === '' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50' }}">
            <i class="bx bx-id-card text-lg"></i> All
            <span class="text-xs rounded-full px-2 py-0.5 {{ $type === '' ? 'bg-indigo-100' : 'bg-gray-100' }}">{{ number_format($totalCount) }}</span>
        </button>
        @foreach($types as $t)
            <button type="button" wire:key="tab-{{ $t->id }}" wire:click="setType('{{ $t->slug }}')"
                class="shrink-0 inline-flex items-center gap-2 rounded-xl border px-4 py-2 text-sm font-medium transition
                    {{ $type === $t->slug ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50' }}">
                <span class="w-6 h-6 rounded-lg inline-flex items-center justify-center {{ Look::classes($t->color, 'icon') }}">
                    <i class="{{ Look::icon($t->icon) }} text-sm"></i>
                </span>
                {{ $t->pluralLabel() }}
                <span class="text-xs rounded-full px-2 py-0.5 {{ $type === $t->slug ? 'bg-indigo-100' : 'bg-gray-100' }}">{{ number_format($counts[$t->id] ?? 0) }}</span>
            </button>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">

        {{-- Toolbar --}}
        <div class="px-5 py-4 border-b border-gray-100 flex flex-wrap items-center gap-3">
            <div class="relative w-full sm:flex-1 sm:min-w-52">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input type="text" wire:model.live.debounce.400ms="search" autocomplete="off"
                    placeholder="Search name, company, email, phone or code…"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-xl border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            <select wire:model.live="status" class="rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <option value="">All statuses</option>
                @foreach($statuses as $s)
                    <option value="{{ $s->value }}">{{ $s->label() }}</option>
                @endforeach
            </select>
            <select wire:model.live="login" class="rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <option value="">Login: any</option>
                <option value="with">Has login</option>
                <option value="without">No login</option>
            </select>
            @can('profile.delete')
                <button type="button" wire:click="$toggle('trashed')"
                    class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-sm transition {{ $trashed ? 'border-red-300 bg-red-50 text-red-700' : 'border-gray-300 text-gray-600 hover:bg-gray-50' }}">
                    <i class="bx bx-trash"></i> Trash
                    @if($trashedCount) <span class="text-xs">({{ $trashedCount }})</span> @endif
                </button>
            @endcan
            @if($search || $status || $login || $trashed)
                <button type="button" wire:click="clearFilters" class="text-sm text-gray-500 hover:text-gray-800 underline">Clear</button>
            @endif
        </div>

        {{-- Table --}}
        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Profile</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Types &amp; codes</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide hidden md:table-cell">Contact</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Login</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Status</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($profiles as $profile)
                        <tr wire:key="p-{{ $profile->id }}" class="hover:bg-gray-50/50 transition">
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-3 min-w-0">
                                    <img src="{{ $profile->avatarUrl() }}" alt="" class="w-9 h-9 rounded-full object-cover shrink-0 bg-gray-100">
                                    <div class="min-w-0">
                                        @if(! $trashed && auth()->user()->can('profile.edit'))
                                            <a href="{{ route('admin.profiles.edit', $profile) }}" class="text-sm font-semibold text-gray-900 hover:text-indigo-600 truncate block">{{ $profile->display_name }}</a>
                                        @else
                                            <span class="text-sm font-semibold text-gray-900 truncate block">{{ $profile->display_name }}</span>
                                        @endif
                                        <span class="text-xs text-gray-400 inline-flex items-center gap-1">
                                            <i class="bx {{ $profile->kind?->value === 'organization' ? 'bx-buildings' : 'bx-user' }}"></i>
                                            {{ $profile->kind?->label() }}
                                            @if($profile->kind?->value !== 'organization' && $profile->company_name) · {{ $profile->company_name }} @endif
                                        </span>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex flex-wrap gap-1">
                                    @forelse($profile->types as $t)
                                        <span class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ Look::classes($t->color) }} {{ $t->pivot->is_active ? '' : 'opacity-50 line-through' }}"
                                            title="{{ $t->name }}{{ $t->pivot->is_active ? '' : ' (inactive)' }}">
                                            <i class="{{ Look::icon($t->icon) }}"></i>
                                            <span class="font-mono">{{ $t->pivot->code }}</span>
                                        </span>
                                    @empty
                                        <span class="text-xs text-gray-400">—</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-5 py-3 hidden md:table-cell">
                                <div class="text-sm text-gray-700 truncate max-w-56">{{ $profile->email ?? '—' }}</div>
                                <div class="text-xs text-gray-400">{{ $profile->fullPhone() }}</div>
                            </td>
                            <td class="px-5 py-3">
                                @if($profile->user)
                                    @php $active = $profile->user->status?->isActive() ?? true; @endphp
                                    <span class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ $active ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20' }}"
                                        title="{{ $profile->user->email }}">
                                        <i class="bx {{ $active ? 'bx-log-in' : 'bx-lock-alt' }}"></i>
                                        {{ $active ? 'Enabled' : 'Disabled' }}
                                    </span>
                                @else
                                    <span class="text-xs text-gray-400">No login</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ $profile->status?->badgeClasses() }}">
                                    {{ $profile->status?->label() }}
                                </span>
                            </td>
                            <td class="px-5 py-3 text-right whitespace-nowrap">
                                @if($trashed)
                                    @can('profile.delete')
                                        <button type="button" wire:click="restore('{{ $profile->uuid }}')" title="Restore"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-emerald-50 hover:text-emerald-600 transition">
                                            <i class="bx bx-undo text-lg"></i>
                                        </button>
                                        <button type="button" title="Delete permanently"
                                            @click="Swal.fire({
                                                title: 'Delete permanently?',
                                                text: @js($profile->display_name . ' and all its type codes will be removed. This cannot be undone.'),
                                                icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Delete'
                                            }).then(r => { if (r.isConfirmed) $wire.forceDelete('{{ $profile->uuid }}') })"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                            <i class="bx bx-x-circle text-lg"></i>
                                        </button>
                                    @endcan
                                @else
                                    @can('profile.edit')
                                        <a href="{{ route('admin.profiles.edit', $profile) }}" title="Edit"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                            <i class="bx bx-edit text-lg"></i>
                                        </a>
                                    @endcan
                                    @can('profile.delete')
                                        <button type="button" title="Move to trash"
                                            @click="Swal.fire({
                                                title: 'Move to trash?',
                                                text: @js($profile->display_name . ' will be moved to trash. A linked login will be disabled.'),
                                                icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Move to trash'
                                            }).then(r => { if (r.isConfirmed) $wire.delete('{{ $profile->uuid }}') })"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                            <i class="bx bx-trash text-lg"></i>
                                        </button>
                                    @endcan
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-16 text-center">
                                <div class="flex flex-col items-center gap-3">
                                    <div class="w-14 h-14 rounded-full bg-gray-100 flex items-center justify-center">
                                        <i class="{{ $currentType ? Look::icon($currentType->icon) : 'bx bx-id-card' }} text-2xl text-gray-400"></i>
                                    </div>
                                    <div>
                                        <p class="text-sm font-semibold text-gray-700">
                                            {{ $trashed ? 'Trash is empty' : 'No ' . Str::lower($currentType?->pluralLabel() ?? 'profiles') . ' found' }}
                                        </p>
                                        <p class="text-xs text-gray-400 mt-0.5">{{ $search || $status || $login ? 'Try changing the filters.' : 'Profiles you add will appear here.' }}</p>
                                    </div>
                                    @if(! $trashed)
                                        @can('profile.create')
                                            <a href="{{ route('admin.profiles.create', array_filter(['type' => $currentType?->slug])) }}"
                                                class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">
                                                Add {{ $currentType?->name ?? 'Profile' }}
                                            </a>
                                        @endcan
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($profiles->hasPages())
            <div class="px-5 py-3 border-t border-gray-100">{{ $profiles->links() }}</div>
        @endif
    </div>
</div>
