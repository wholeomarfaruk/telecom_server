@php use App\Support\ProfileTypeAppearance as Look; @endphp
<div x-data x-init="$store.pageName = { name: 'Profile Types', slug: 'profile-types' }">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
        <div>
            <p class="text-sm text-gray-500 max-w-2xl">
                Define the kinds of profile your project works with — customers, employees, vendors, patients, students…
                Each type gets its own code series, login rules and custom fields.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('admin.profiles.index') }}"
                class="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-50 transition">
                <i class="bx bx-id-card text-base"></i> All Profiles
            </a>
            @can('profile_type.manage')
                <button wire:click="create" type="button"
                    class="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
                    </svg>
                    Add Profile Type
                </button>
            @endcan
        </div>
    </div>

    {{-- Type cards --}}
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
        @forelse($types as $type)
            <div wire:key="type-{{ $type->id }}"
                class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 flex flex-col {{ $type->is_active ? '' : 'opacity-60' }}">
                <div class="flex items-start gap-3">
                    <div class="w-11 h-11 rounded-xl flex items-center justify-center shrink-0 {{ Look::classes($type->color, 'icon') }}">
                        <i class="{{ Look::icon($type->icon) }} text-2xl"></i>
                    </div>
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2">
                            <h3 class="text-base font-semibold text-gray-900 truncate">{{ $type->name }}</h3>
                            @unless($type->is_active)
                                <span class="text-[10px] font-semibold uppercase tracking-wide text-gray-500 bg-gray-100 rounded px-1.5 py-0.5">Inactive</span>
                            @endunless
                        </div>
                        <p class="text-xs text-gray-400 font-mono">{{ $type->slug }} · {{ $type->formatCode($type->next_number) }} next</p>
                    </div>
                    @can('profile_type.manage')
                        <button wire:click="toggleActive({{ $type->id }})" type="button"
                            title="{{ $type->is_active ? 'Deactivate' : 'Activate' }}"
                            class="relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors {{ $type->is_active ? 'bg-indigo-500' : 'bg-gray-300' }}">
                            <span class="inline-block h-3.5 w-3.5 transform rounded-full bg-white shadow transition-transform {{ $type->is_active ? 'translate-x-4.5' : 'translate-x-0.5' }}"></span>
                        </button>
                    @endcan
                </div>

                @if($type->description)
                    <p class="text-sm text-gray-500 mt-3">{{ $type->description }}</p>
                @endif

                <div class="flex flex-wrap gap-1.5 mt-4">
                    @if($type->allow_login)
                        <span class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset bg-emerald-50 text-emerald-700 ring-emerald-600/20">
                            <i class="bx bx-log-in"></i> Login allowed
                        </span>
                        @if($type->default_role)
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset bg-gray-50 text-gray-600 ring-gray-500/20">Role: {{ $type->default_role }}</span>
                        @endif
                        @if($type->defaultPanel)
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset bg-gray-50 text-gray-600 ring-gray-500/20">{{ $type->defaultPanel->name }}</span>
                        @endif
                        @if($type->assign_on_registration)
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset bg-sky-50 text-sky-700 ring-sky-600/20">Auto on sign-up</span>
                        @endif
                    @else
                        <span class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset bg-gray-50 text-gray-500 ring-gray-500/20">
                            <i class="bx bx-block"></i> No login
                        </span>
                    @endif
                    <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset bg-gray-50 text-gray-600 ring-gray-500/20">
                        {{ count($type->normalizedFields()) }} custom {{ Str::plural('field', count($type->normalizedFields())) }}
                    </span>
                </div>

                <div class="mt-auto pt-4 flex items-center justify-between border-t border-gray-100 mt-4">
                    <a href="{{ route('admin.profiles.index', ['type' => $type->slug]) }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-700">
                        {{ number_format($type->assignments_count) }} {{ Str::plural('profile', $type->assignments_count) }} →
                    </a>
                    @can('profile_type.manage')
                        <div class="flex items-center gap-1">
                            <button wire:click="move({{ $type->id }}, -1)" type="button" title="Move up"
                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-700 transition">
                                <i class="bx bx-chevron-left text-lg"></i>
                            </button>
                            <button wire:click="move({{ $type->id }}, 1)" type="button" title="Move down"
                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-700 transition">
                                <i class="bx bx-chevron-right text-lg"></i>
                            </button>
                            <button wire:click="edit({{ $type->id }})" type="button" title="Edit"
                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                <i class="bx bx-edit text-lg"></i>
                            </button>
                            <button type="button" title="Delete"
                                @click="Swal.fire({
                                    title: 'Delete profile type?',
                                    text: @js($type->name . ' will be removed permanently.'),
                                    icon: 'warning',
                                    showCancelButton: true,
                                    confirmButtonColor: '#ef4444',
                                    confirmButtonText: 'Delete'
                                }).then(r => { if (r.isConfirmed) $wire.delete({{ $type->id }}) })"
                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                <i class="bx bx-trash text-lg"></i>
                            </button>
                        </div>
                    @endcan
                </div>
            </div>
        @empty
            <div class="md:col-span-2 xl:col-span-3 bg-white rounded-2xl border border-dashed border-gray-300 p-12 text-center">
                <i class="bx bx-id-card text-4xl text-gray-300"></i>
                <p class="text-sm font-semibold text-gray-700 mt-2">No profile types yet</p>
                <p class="text-xs text-gray-400 mt-1">Create Customer, Employee, Vendor or any type your project needs.</p>
            </div>
        @endforelse
    </div>

    {{-- ═══════════════ Create / Edit modal ═══════════════ --}}
    <div x-cloak x-data="{ open: @entangle('modal') }" x-show="open" x-transition.opacity
        class="fixed inset-0 z-50 flex items-start sm:items-center justify-center bg-black/60 p-4 overflow-y-auto" role="dialog">
        <div class="w-full max-w-3xl bg-white rounded-2xl shadow-2xl my-8" @click.outside="open = false">

            <div class="flex items-center gap-3 px-6 py-4 border-b border-gray-100">
                <div class="w-9 h-9 rounded-lg flex items-center justify-center shrink-0 {{ Look::classes($color, 'icon') }}">
                    <i class="{{ Look::icon($icon) }} text-xl"></i>
                </div>
                <div class="flex-1">
                    <h2 class="text-base font-semibold text-gray-900">{{ $editingId ? 'Edit Profile Type' : 'New Profile Type' }}</h2>
                    <p class="text-xs text-gray-400">Code preview: <span class="font-mono">{{ ($code_prefix ? strtoupper($code_prefix) . '-' : '') . str_pad((string) max(1, (int) $next_number), max(1, min(10, (int) $code_padding)), '0', STR_PAD_LEFT) }}</span></p>
                </div>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>

            <form wire:submit.prevent="save" class="px-6 py-5 space-y-6">

                {{-- Basics --}}
                <section class="space-y-4">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-400">Basics</h3>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Name (singular) <span class="text-red-500">*</span></label>
                            <input wire:model.live.debounce.300ms="name" type="text" placeholder="e.g. Customer"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Plural name</label>
                            <input wire:model="plural_name" type="text" placeholder="e.g. Customers"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            @error('plural_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Slug <span class="text-red-500">*</span> <span class="text-gray-400 font-normal">(used in code)</span></label>
                            <input wire:model="slug" type="text" placeholder="customer"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm font-mono focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            @error('slug') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Description</label>
                        <input wire:model="description" type="text" placeholder="Who belongs to this type?"
                            class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Icon</label>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach($icons as $i)
                                    <button type="button" wire:click="$set('icon', '{{ $i }}')" title="{{ $i }}"
                                        class="w-9 h-9 rounded-lg flex items-center justify-center border transition {{ $icon === $i ? 'border-indigo-500 bg-indigo-50 text-indigo-600' : 'border-gray-200 text-gray-500 hover:bg-gray-50' }}">
                                        <i class="{{ Look::icon($i) }} text-lg"></i>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Color</label>
                            <div class="flex flex-wrap gap-2">
                                @foreach($colors as $c)
                                    <button type="button" wire:click="$set('color', '{{ $c }}')" title="{{ $c }}"
                                        class="w-8 h-8 rounded-full flex items-center justify-center ring-2 ring-offset-1 transition {{ $color === $c ? 'ring-gray-900' : 'ring-transparent' }}">
                                        <span class="w-6 h-6 rounded-full {{ Look::classes($c, 'dot') }}"></span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </section>

                {{-- Numbering --}}
                <section class="space-y-4">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-400">Code numbering</h3>
                    <div class="grid grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Prefix <span class="text-red-500">*</span></label>
                            <input wire:model.live.debounce.300ms="code_prefix" type="text" placeholder="CUS" maxlength="10"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm font-mono uppercase focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            @error('code_prefix') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Digits</label>
                            <input wire:model.live.debounce.300ms="code_padding" type="number" min="1" max="10"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            @error('code_padding') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Next number</label>
                            <input wire:model.live.debounce.300ms="next_number" type="number" min="1"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                            @error('next_number') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </section>

                {{-- Login --}}
                <section class="space-y-4">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-400">Login access</h3>
                    <label class="flex items-start gap-3 cursor-pointer">
                        <input type="checkbox" wire:model.live="allow_login" class="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                        <span>
                            <span class="block text-sm font-medium text-gray-800">Profiles of this type can have a login account</span>
                            <span class="block text-xs text-gray-400">Admins can then enable login per profile. Leave off for records only (e.g. vendors).</span>
                        </span>
                    </label>

                    @if($allow_login)
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pl-7">
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Default role</label>
                                <select wire:model="default_role" class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                    <option value="">— None —</option>
                                    @foreach($roles as $r)
                                        <option value="{{ $r }}">{{ $r }}</option>
                                    @endforeach
                                </select>
                                @error('default_role') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Default panel</label>
                                <select wire:model="default_panel_id" class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                    <option value="">— None —</option>
                                    @foreach($panels as $p)
                                        <option value="{{ $p->id }}">{{ $p->name }}</option>
                                    @endforeach
                                </select>
                                @error('default_panel_id') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <label class="sm:col-span-2 flex items-start gap-3 cursor-pointer">
                                <input type="checkbox" wire:model="assign_on_registration" class="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                <span>
                                    <span class="block text-sm font-medium text-gray-800">Assign automatically on public sign-up</span>
                                    <span class="block text-xs text-gray-400">New self-registered users get a profile of this type.</span>
                                </span>
                            </label>
                        </div>
                    @endif
                </section>

                {{-- Custom fields --}}
                <section class="space-y-3">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-400">Custom fields</h3>
                            <p class="text-xs text-gray-400 mt-0.5">Extra data captured only for this type (e.g. salary for employees). Renaming a key hides values saved under the old key.</p>
                        </div>
                        <button type="button" wire:click="addField"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-indigo-700 bg-indigo-50 rounded-lg hover:bg-indigo-100 transition shrink-0">
                            <i class="bx bx-plus"></i> Add field
                        </button>
                    </div>

                    @forelse($fields as $i => $field)
                        <div wire:key="field-{{ $i }}" class="rounded-xl border border-gray-200 bg-gray-50/60 p-3">
                            <div class="grid grid-cols-12 gap-2 items-start">
                                <div class="col-span-12 sm:col-span-4">
                                    <input wire:model.live.debounce.400ms="fields.{{ $i }}.label" type="text" placeholder="Label"
                                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                    @error("fields.$i.label") <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                </div>
                                <div class="col-span-6 sm:col-span-3">
                                    <input wire:model.blur="fields.{{ $i }}.key" type="text" placeholder="key"
                                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-mono bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                    @error("fields.$i.key") <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                </div>
                                <div class="col-span-6 sm:col-span-3">
                                    <select wire:model.live="fields.{{ $i }}.type"
                                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                        @foreach($fieldTypes as $ft)
                                            <option value="{{ $ft->value }}">{{ $ft->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-span-12 sm:col-span-2 flex items-center justify-end gap-0.5">
                                    <button type="button" wire:click="moveField({{ $i }}, -1)" title="Up" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-white hover:text-gray-700"><i class="bx bx-chevron-up text-lg"></i></button>
                                    <button type="button" wire:click="moveField({{ $i }}, 1)" title="Down" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-white hover:text-gray-700"><i class="bx bx-chevron-down text-lg"></i></button>
                                    <button type="button" wire:click="removeField({{ $i }})" title="Remove" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500"><i class="bx bx-trash text-lg"></i></button>
                                </div>

                                @if(($field['type'] ?? '') === 'select')
                                    <div class="col-span-12">
                                        <input wire:model.blur="fields.{{ $i }}.options_text" type="text" placeholder="Options, comma separated — e.g. Retail, Wholesale, VIP"
                                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                        @error("fields.$i.options_text") <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                    </div>
                                @endif

                                <div class="col-span-12 sm:col-span-8">
                                    @if(! in_array($field['type'] ?? '', ['checkbox', 'select', 'date']))
                                        <input wire:model.blur="fields.{{ $i }}.placeholder" type="text" placeholder="Placeholder (optional)"
                                            class="w-full rounded-lg border border-gray-200 px-3 py-1.5 text-xs bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                                    @endif
                                </div>
                                <label class="col-span-12 sm:col-span-4 flex items-center justify-end gap-2 text-xs text-gray-600 cursor-pointer pt-1.5">
                                    <input type="checkbox" wire:model="fields.{{ $i }}.required" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                    Required
                                </label>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl border border-dashed border-gray-300 px-4 py-6 text-center text-xs text-gray-400">
                            No custom fields. Every profile already has name, contact, identity and address fields.
                        </div>
                    @endforelse
                </section>

                <label class="flex items-center gap-3 cursor-pointer">
                    <input type="checkbox" wire:model="is_active" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                    <span class="text-sm text-gray-700">Active <span class="text-xs text-gray-400">(inactive types are hidden from forms and the sidebar)</span></span>
                </label>

                <div class="flex items-center justify-end gap-2 pt-4 border-t border-gray-100">
                    <button @click="open = false" type="button"
                        class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">
                        Cancel
                    </button>
                    <button type="submit" wire:loading.attr="disabled"
                        class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition disabled:opacity-60">
                        {{ $editingId ? 'Save changes' : 'Create type' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
