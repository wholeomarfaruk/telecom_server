@php
    use App\Support\ProfileTypeAppearance as Look;
    $isEdit       = (bool) $profile?->exists;
    $linkedUser   = $profile?->user;
    $canLogin     = auth()->user()->can('profile.login_manage');
    $input        = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $label        = 'block text-xs font-medium text-gray-600 mb-1.5';
    $card         = 'bg-white rounded-2xl border border-gray-200 shadow-sm';
    $pageTitle    = $isEdit ? 'Edit Profile' : 'New ' . ($this->selectedTypeModels->count() === 1 ? $this->selectedTypeModels->first()->name : 'Profile');
@endphp
<div x-data x-init="$store.pageName = { name: @js($pageTitle), slug: 'profiles' }">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
        <a href="{{ route('admin.profiles.index', array_filter(['type' => $this->selectedTypeModels->count() === 1 ? $this->selectedTypeModels->first()->slug : null])) }}"
            class="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-800">
            <i class="bx bx-arrow-back"></i> Back to profiles
        </a>
        <div class="flex items-center gap-2">
            <span wire:dirty class="text-xs font-medium text-amber-600">Unsaved changes</span>
            <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save"
                class="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm disabled:opacity-60">
                <i class="bx bx-loader-alt animate-spin" wire:loading wire:target="save"></i>
                <i class="bx bx-check" wire:loading.remove wire:target="save"></i>
                {{ $isEdit ? 'Save changes' : 'Create profile' }}
            </button>
        </div>
    </div>

    @if($errors->any())
        <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            Please fix the highlighted fields{{ $errors->count() > 1 ? ' (' . $errors->count() . ' issues)' : '' }}.
        </div>
    @endif

    <form wire:submit.prevent="save" class="grid grid-cols-1 xl:grid-cols-3 gap-6">

        {{-- ═══════════════════ Main column ═══════════════════ --}}
        <div class="xl:col-span-2 space-y-6">

            {{-- Profile types --}}
            <div class="{{ $card }} p-5">
                <div class="flex items-center justify-between mb-3">
                    <div>
                        <h2 class="text-sm font-semibold text-gray-900">Profile types</h2>
                        <p class="text-xs text-gray-400">One person or organization can hold several types — e.g. customer and vendor.</p>
                    </div>
                    @can('profile_type.manage')
                        <a href="{{ route('admin.profiles.types') }}" class="text-xs text-indigo-600 hover:text-indigo-700 shrink-0">Manage types</a>
                    @endcan
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                    @foreach($this->availableTypes as $type)
                        @php
                            $selected   = in_array($type->id, array_map('intval', $selectedTypes), true);
                            $assignment = $profile?->types->firstWhere('id', $type->id)?->pivot;
                        @endphp
                        <div wire:key="type-pick-{{ $type->id }}"
                            class="relative rounded-xl border p-3 transition {{ $selected ? 'border-indigo-500 bg-indigo-50/50 ring-1 ring-indigo-500' : 'border-gray-200 hover:bg-gray-50' }}">
                            <button type="button" wire:click="toggleType({{ $type->id }})" class="flex items-center gap-3 w-full text-left">
                                <span class="w-9 h-9 rounded-lg flex items-center justify-center shrink-0 {{ Look::classes($type->color, 'icon') }}">
                                    <i class="{{ Look::icon($type->icon) }} text-lg"></i>
                                </span>
                                <span class="flex-1 min-w-0">
                                    <span class="block text-sm font-medium text-gray-900 truncate">{{ $type->name }}</span>
                                    <span class="block text-xs text-gray-400 font-mono truncate">
                                        {{ $assignment?->code ?? ($selected ? 'Code on save' : $type->code_prefix . '-…') }}
                                    </span>
                                </span>
                                <i class="bx {{ $selected ? 'bxs-check-circle text-indigo-600' : 'bx-circle text-gray-300' }} text-xl"></i>
                            </button>
                            @if($assignment)
                                <button type="button" wire:click="toggleAssignment({{ $type->id }})"
                                    class="mt-2 text-[11px] font-medium {{ $assignment->is_active ? 'text-gray-400 hover:text-amber-600' : 'text-amber-600 hover:text-emerald-600' }}">
                                    {{ $assignment->is_active ? 'Mark inactive' : 'Inactive — re-activate' }}
                                </button>
                            @endif
                        </div>
                    @endforeach
                </div>
                @error('selectedTypes') <p class="text-xs text-red-500 mt-2">{{ $message }}</p> @enderror
            </div>

            {{-- Identity --}}
            <div class="{{ $card }} p-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-sm font-semibold text-gray-900">Basic information</h2>
                    <div class="inline-flex rounded-lg bg-gray-100 p-0.5">
                        @foreach($kinds as $k)
                            <button type="button" wire:click="$set('kind', '{{ $k->value }}')"
                                class="px-3 py-1.5 text-xs font-medium rounded-md transition {{ $kind === $k->value ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700' }}">
                                <i class="bx {{ $k->value === 'organization' ? 'bx-buildings' : 'bx-user' }}"></i> {{ $k->label() }}
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    @if($kind === 'individual')
                        <div>
                            <label class="{{ $label }}">First name <span class="text-red-500">*</span></label>
                            <input wire:model="first_name" type="text" class="{{ $input }}" autocomplete="off">
                            @error('first_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $label }}">Last name</label>
                            <input wire:model="last_name" type="text" class="{{ $input }}" autocomplete="off">
                            @error('last_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $label }}">Company / organization</label>
                            <input wire:model="company_name" type="text" class="{{ $input }}" autocomplete="off">
                        </div>
                        <div>
                            <label class="{{ $label }}">Designation / title</label>
                            <input wire:model="designation" type="text" class="{{ $input }}" placeholder="e.g. Purchase Manager">
                        </div>
                        <div>
                            <label class="{{ $label }}">Gender</label>
                            <select wire:model="gender" class="{{ $input }}">
                                <option value="">—</option>
                                @foreach($genders as $g)
                                    <option value="{{ $g->slug }}">{{ $g->name }}</option>
                                @endforeach
                            </select>
                            @error('gender') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $label }}">Date of birth</label>
                            <input wire:model="date_of_birth" type="date" class="{{ $input }}">
                            @error('date_of_birth') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                    @else
                        <div class="sm:col-span-2">
                            <label class="{{ $label }}">Organization name <span class="text-red-500">*</span></label>
                            <input wire:model="company_name" type="text" class="{{ $input }}" autocomplete="off">
                            @error('company_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $label }}">Contact person / designation</label>
                            <input wire:model="designation" type="text" class="{{ $input }}">
                        </div>
                    @endif
                    <div>
                        <label class="{{ $label }}">Display name <span class="text-gray-400 font-normal">(auto if blank)</span></label>
                        <input wire:model="display_name" type="text" class="{{ $input }}"
                            placeholder="{{ $kind === 'organization' ? ($company_name ?: 'Organization name') : (trim($first_name . ' ' . $last_name) ?: 'First + last name') }}">
                        @error('display_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>

            {{-- Contact --}}
            <div class="{{ $card }} p-5 space-y-4">
                <h2 class="text-sm font-semibold text-gray-900">Contact</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="{{ $label }}">Email</label>
                        <input wire:model.blur="email" type="email" class="{{ $input }}" autocomplete="off">
                        @error('email') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $label }}">Website</label>
                        <input wire:model="website" type="url" class="{{ $input }}" placeholder="https://">
                        @error('website') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <x-phone-input code="country_code" phone="phone" label="Phone" />
                    <x-phone-input code="alt_country_code" phone="alt_phone" label="Alternative phone / WhatsApp" />
                </div>
            </div>

            {{-- Address & legal --}}
            <div class="{{ $card }} p-5 space-y-4">
                <h2 class="text-sm font-semibold text-gray-900">Address &amp; legal</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2">
                        <label class="{{ $label }}">Address line 1</label>
                        <input wire:model="address_line_1" type="text" class="{{ $input }}">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="{{ $label }}">Address line 2</label>
                        <input wire:model="address_line_2" type="text" class="{{ $input }}">
                    </div>
                    <div>
                        <label class="{{ $label }}">City</label>
                        <input wire:model="city" type="text" class="{{ $input }}">
                    </div>
                    <div>
                        <label class="{{ $label }}">State / region</label>
                        <input wire:model="state" type="text" class="{{ $input }}">
                    </div>
                    <div>
                        <label class="{{ $label }}">Postal code</label>
                        <input wire:model="postal_code" type="text" class="{{ $input }}">
                    </div>
                    <div>
                        <label class="{{ $label }}">Country</label>
                        <select wire:model="country" class="{{ $input }}">
                            <option value="">—</option>
                            @foreach($countryList as $c)
                                <option value="{{ $c->code }}">{{ $c->emoji_flag }} {{ $c->name }}</option>
                            @endforeach
                        </select>
                        @error('country') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $label }}">ID number <span class="text-gray-400 font-normal">(NID / passport)</span></label>
                        <input wire:model="identity_number" type="text" class="{{ $input }}">
                    </div>
                    <div>
                        <label class="{{ $label }}">Tax number <span class="text-gray-400 font-normal">(VAT / TIN / BIN)</span></label>
                        <input wire:model="tax_number" type="text" class="{{ $input }}">
                    </div>
                </div>
            </div>

            {{-- Custom fields per selected type --}}
            @foreach($this->selectedTypeModels as $type)
                @php $typeFields = $type->normalizedFields(); @endphp
                @if(count($typeFields))
                    <div wire:key="meta-card-{{ $type->id }}" class="{{ $card }} p-5 space-y-4">
                        <div class="flex items-center gap-2">
                            <span class="w-7 h-7 rounded-lg flex items-center justify-center {{ Look::classes($type->color, 'icon') }}">
                                <i class="{{ Look::icon($type->icon) }}"></i>
                            </span>
                            <h2 class="text-sm font-semibold text-gray-900">{{ $type->name }} details</h2>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            @foreach($typeFields as $f)
                                @php $model = "meta.{$type->id}.{$f['key']}"; @endphp
                                <div wire:key="meta-{{ $type->id }}-{{ $f['key'] }}" class="{{ $f['type'] === 'textarea' ? 'sm:col-span-2' : '' }}">
                                    @if($f['type'] === 'checkbox')
                                        <label class="flex items-center gap-2 mt-6 cursor-pointer">
                                            <input type="checkbox" wire:model="{{ $model }}" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                            <span class="text-sm text-gray-700">{{ $f['label'] }}</span>
                                        </label>
                                    @else
                                        <label class="{{ $label }}">{{ $f['label'] }} @if($f['required']) <span class="text-red-500">*</span> @endif</label>
                                        @switch($f['type'])
                                            @case('textarea')
                                                <textarea wire:model="{{ $model }}" rows="3" class="{{ $input }}" placeholder="{{ $f['placeholder'] }}"></textarea>
                                                @break
                                            @case('select')
                                                <select wire:model="{{ $model }}" class="{{ $input }}">
                                                    <option value="">—</option>
                                                    @foreach($f['options'] as $opt)
                                                        <option value="{{ $opt }}">{{ $opt }}</option>
                                                    @endforeach
                                                </select>
                                                @break
                                            @default
                                                <input wire:model="{{ $model }}" type="{{ $f['type'] }}" class="{{ $input }}" placeholder="{{ $f['placeholder'] }}" @if($f['type'] === 'number') step="any" @endif>
                                        @endswitch
                                    @endif
                                    @error($model) <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endforeach

            {{-- Notes --}}
            <div class="{{ $card }} p-5">
                <label class="block text-sm font-semibold text-gray-900 mb-2">Internal notes</label>
                <textarea wire:model="notes" rows="4" class="{{ $input }}" placeholder="Only visible to admins"></textarea>
                @error('notes') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
            </div>
        </div>

        {{-- ═══════════════════ Side column ═══════════════════ --}}
        <div class="space-y-6">

            {{-- Photo + status --}}
            <div class="{{ $card }} p-5 space-y-4">
                <x-media-picker-field field="avatar_id" :value="$avatar_id" label="Photo / logo" type="image" placeholder="Select image" />
                @if($avatar_id)
                    <button type="button" wire:click="$set('avatar_id', null)" class="text-xs text-red-500 hover:text-red-600">Remove photo</button>
                @endif
                <div>
                    <label class="{{ $label }}">Profile status</label>
                    <select wire:model="status" class="{{ $input }}">
                        @foreach($statuses as $s)
                            <option value="{{ $s->value }}">{{ $s->label() }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-gray-400 mt-1">Business status of the record. Login access is controlled separately below.</p>
                </div>
            </div>

            {{-- Login access --}}
            <div class="{{ $card }} p-5 space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-gray-900">Login access</h2>
                        <p class="text-xs text-gray-400">Optional — most customers or vendors never need to sign in.</p>
                    </div>
                    @if($canLogin && ! $this->isSuperadminLogin && ($this->loginAllowed || $linkedUser))
                        <button type="button" wire:click="$toggle('loginEnabled')" role="switch" aria-checked="{{ $loginEnabled ? 'true' : 'false' }}"
                            class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors {{ $loginEnabled ? 'bg-indigo-600' : 'bg-gray-300' }}">
                            <span class="inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform {{ $loginEnabled ? 'translate-x-6' : 'translate-x-1' }}"></span>
                        </button>
                    @endif
                </div>
                @error('loginEnabled') <p class="text-xs text-red-500">{{ $message }}</p> @enderror

                @if($linkedUser)
                    <div class="flex items-center gap-3 rounded-xl border border-gray-200 bg-gray-50 p-3">
                        <img src="{{ $linkedUser->avatarUrl() }}" alt="" class="w-9 h-9 rounded-full object-cover">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-gray-900 truncate">{{ $linkedUser->email }}</p>
                            <p class="text-xs {{ ($linkedUser->status?->isActive() ?? true) ? 'text-emerald-600' : 'text-amber-600' }}">
                                {{ ($linkedUser->status?->isActive() ?? true) ? 'Can sign in' : 'Sign-in disabled' }}
                                @if($linkedUser->roleName()) · {{ $linkedUser->roleName() }} @endif
                            </p>
                        </div>
                    </div>
                @endif

                @if(! $canLogin)
                    <p class="text-xs text-gray-400">You don't have permission to manage logins.</p>
                @elseif($this->isSuperadminLogin)
                    <p class="text-xs text-gray-500">This profile belongs to the superadmin. Manage that account from the Users page.</p>
                @elseif(! $this->loginAllowed && ! $linkedUser)
                    <div class="rounded-xl border border-dashed border-gray-300 px-3 py-4 text-center text-xs text-gray-400">
                        @if(empty($selectedTypes))
                            Select a profile type first.
                        @else
                            The selected {{ Str::plural('type', count($selectedTypes)) }} don't allow login. Enable "login" on a profile type to use this.
                        @endif
                    </div>
                @elseif($loginEnabled)
                    @unless($linkedUser)
                        <div class="inline-flex w-full rounded-lg bg-gray-100 p-0.5">
                            <button type="button" wire:click="$set('loginMode', 'new')"
                                class="flex-1 px-3 py-1.5 text-xs font-medium rounded-md transition {{ $loginMode === 'new' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500' }}">New account</button>
                            <button type="button" wire:click="$set('loginMode', 'existing')"
                                class="flex-1 px-3 py-1.5 text-xs font-medium rounded-md transition {{ $loginMode === 'existing' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500' }}">Link existing user</button>
                        </div>
                    @endunless

                    @if(! $linkedUser && $loginMode === 'existing')
                        <div>
                            <label class="{{ $label }}">User account <span class="text-red-500">*</span></label>
                            <select wire:model="linkUserId" class="{{ $input }}">
                                <option value="">Select a user without a profile…</option>
                                @foreach($linkableUsers as $u)
                                    <option value="{{ $u->id }}">{{ $u->name }} — {{ $u->email }}</option>
                                @endforeach
                            </select>
                            @error('linkUserId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                    @else
                        <div>
                            <label class="{{ $label }}">Login email <span class="text-red-500">*</span></label>
                            <input wire:model="loginEmail" type="email" class="{{ $input }}" autocomplete="off">
                            @error('loginEmail') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $label }}">{{ $linkedUser ? 'New password (optional)' : 'Password' }}</label>
                            <input wire:model="loginPassword" type="password" class="{{ $input }}" autocomplete="new-password"
                                placeholder="{{ $linkedUser ? 'Leave blank to keep current' : 'Min. 8 characters' }}">
                            @error('loginPassword') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        @unless($linkedUser)
                            <label class="flex items-start gap-2 cursor-pointer">
                                <input type="checkbox" wire:model.live="loginSendInvite" class="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                <span class="text-xs text-gray-600">Email a link so they set their own password (used when password is blank)</span>
                            </label>
                        @endunless
                    @endif

                    <div>
                        <label class="{{ $label }}">Role</label>
                        <select wire:model="loginRole" class="{{ $input }}">
                            <option value="">Type default</option>
                            @foreach($roles as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </select>
                        @error('loginRole') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $label }}">Panels</label>
                        <div class="space-y-1.5">
                            @foreach($panels as $p)
                                <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                                    <input type="checkbox" value="{{ $p->id }}" wire:model="loginPanels" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                    {{ $p->name }}
                                </label>
                            @endforeach
                        </div>
                        @error('loginPanels') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <p class="text-[11px] text-gray-400">Changes apply when you save.</p>
                @elseif($linkedUser)
                    <p class="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2">Login is off — saving will block this account from signing in. Switch on to re-enable.</p>
                @else
                    <p class="text-xs text-gray-500">No login. Switch on to create an account or link an existing user.</p>
                @endif

                @if($canLogin && $linkedUser && ! $this->isSuperadminLogin)
                    <div class="flex flex-wrap gap-2 pt-3 border-t border-gray-100">
                        <button type="button" wire:click="sendResetLink"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">
                            <i class="bx bx-envelope"></i> Send password link
                        </button>
                        <button type="button"
                            @click="Swal.fire({
                                title: 'Unlink user account?',
                                text: 'The user account stays, but is no longer connected to this profile.',
                                icon: 'question', showCancelButton: true, confirmButtonText: 'Unlink'
                            }).then(r => { if (r.isConfirmed) $wire.unlinkUser() })"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-red-600 bg-white border border-red-200 rounded-lg hover:bg-red-50">
                            <i class="bx bx-unlink"></i> Unlink
                        </button>
                    </div>
                @endif
            </div>

            {{-- Record info --}}
            @if($isEdit)
                <div class="{{ $card }} p-5">
                    <h2 class="text-sm font-semibold text-gray-900 mb-3">Record</h2>
                    <dl class="space-y-2 text-xs">
                        @foreach($profile->types as $t)
                            <div class="flex justify-between gap-2">
                                <dt class="text-gray-500">{{ $t->name }} code</dt>
                                <dd class="font-mono text-gray-900">{{ $t->pivot->code }}</dd>
                            </div>
                        @endforeach
                        @if($profile->phoneE164())
                            <div class="flex justify-between gap-2">
                                <dt class="text-gray-500">SMS number</dt>
                                <dd class="font-mono text-gray-900">{{ $profile->phoneE164() }}</dd>
                            </div>
                        @endif
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-500">Profile ID</dt>
                            <dd class="font-mono text-gray-400 truncate" title="{{ $profile->uuid }}">{{ Str::limit($profile->uuid, 13, '…') }}</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-500">Created</dt>
                            <dd class="text-gray-900">{{ $profile->created_at?->format('M j, Y') }} @if($profile->creator) · {{ $profile->creator->name }} @endif</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-500">Updated</dt>
                            <dd class="text-gray-900">{{ $profile->updated_at?->diffForHumans() }}</dd>
                        </div>
                    </dl>
                </div>
            @endif
        </div>
    </form>
</div>
