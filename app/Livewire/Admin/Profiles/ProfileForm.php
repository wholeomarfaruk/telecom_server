<?php

namespace App\Livewire\Admin\Profiles;

use App\Enums\Profile\FieldType;
use App\Enums\Profile\Kind;
use App\Enums\Profile\Status;
use App\Livewire\Traits\WithMediaPicker;
use App\Models\Country;
use App\Models\Gender;
use App\Models\Panel;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Models\User;
use App\Services\ProfileService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Spatie\Permission\Models\Role;

/**
 * Admin → Profiles → Create / Edit. One form for every profile type:
 * master data + the custom fields of each selected type + login access.
 */
class ProfileForm extends Component
{
    use WithMediaPicker;

    public ?Profile $profile = null;

    /* Master data */
    public string $kind = 'individual';
    public string $first_name = '';
    public string $last_name = '';
    public string $company_name = '';
    public string $display_name = '';
    public string $designation = '';
    public string $email = '';
    public string $country_code = '';
    public string $phone = '';
    public string $alt_country_code = '';
    public string $alt_phone = '';
    public string $website = '';
    public string $gender = '';
    public string $date_of_birth = '';
    public string $identity_number = '';
    public string $tax_number = '';
    public string $address_line_1 = '';
    public string $address_line_2 = '';
    public string $city = '';
    public string $state = '';
    public string $postal_code = '';
    public string $country = '';
    public ?int $avatar_id = null;
    public string $notes = '';
    public string $status = 'active';

    /* Types: selected ids + custom field values keyed by type id */
    public array $selectedTypes = [];
    public array $meta = [];

    /* Login access */
    public bool $loginEnabled = false;
    public string $loginMode = 'new';      // new | existing
    public string $loginEmail = '';
    public string $loginPassword = '';
    public bool $loginSendInvite = true;
    public string $loginRole = '';
    public array $loginPanels = [];
    public string $linkUserId = '';

    public function mount(?Profile $profile = null): void
    {
        if ($profile?->exists) {
            abort_unless(auth()->user()->can('profile.edit'), 403);
            $this->profile = $profile->load('types', 'user.roles', 'user.panels');
            $this->fillFromProfile();

            return;
        }

        abort_unless(auth()->user()->can('profile.create'), 403);
        $this->profile = null;
        $this->country_code = $this->alt_country_code = (string) default_phone_code();

        if ($slug = request()->query('type')) {
            $type = ProfileType::active()->where('slug', $slug)->first();
            if ($type) {
                $this->selectedTypes = [$type->id];
                $this->meta[$type->id] = $this->defaultMeta($type);
            }
        }
    }

    /* ───────────────────────── Computed ───────────────────────── */

    /** Active types + any inactive type this profile already holds. */
    #[Computed]
    public function availableTypes(): Collection
    {
        $assigned = $this->profile?->types->pluck('id')->all() ?? [];

        return ProfileType::query()
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $assigned ?: [0]))
            ->ordered()
            ->get();
    }

    #[Computed]
    public function selectedTypeModels(): Collection
    {
        $ids = array_map('intval', $this->selectedTypes);

        return $this->availableTypes->filter(fn ($t) => in_array($t->id, $ids, true))->values();
    }

    #[Computed]
    public function loginAllowed(): bool
    {
        return $this->selectedTypeModels->contains(fn ($t) => $t->allow_login);
    }

    #[Computed]
    public function isSuperadminLogin(): bool
    {
        return (bool) $this->profile?->user?->hasRole('superadmin');
    }

    /* ───────────────────────── Interactions ───────────────────────── */

    public function toggleType(int $typeId): void
    {
        $ids = array_map('intval', $this->selectedTypes);

        if (in_array($typeId, $ids, true)) {
            $this->selectedTypes = array_values(array_diff($ids, [$typeId]));
        } else {
            $ids[] = $typeId;
            $this->selectedTypes = $ids;
            $type = ProfileType::find($typeId);
            if ($type && ! isset($this->meta[$typeId])) {
                $this->meta[$typeId] = $this->defaultMeta($type);
            }
        }

        unset($this->selectedTypeModels, $this->loginAllowed);

        if (! $this->loginAllowed && ! $this->profile?->user) {
            $this->loginEnabled = false;
        }
    }

    public function updatedLoginEnabled(bool $value): void
    {
        if (! $value || $this->profile?->user) {
            return;
        }

        $loginTypes = $this->selectedTypeModels->where('allow_login', true);
        $this->loginEmail = $this->loginEmail ?: $this->email;
        $this->loginRole = $this->loginRole ?: (string) $loginTypes->pluck('default_role')->filter()->first();
        if ($this->loginPanels === []) {
            $this->loginPanels = $loginTypes->pluck('default_panel_id')->filter()->unique()->map(fn ($id) => (string) $id)->values()->all();
        }
    }

    public function updatedEmail(string $value): void
    {
        if (! $this->profile?->user && ($this->loginEmail === '' || $this->loginMode === 'new')) {
            $this->loginEmail = $value;
        }
    }

    public function updatedKind(): void
    {
        $this->resetValidation(['first_name', 'company_name']);
    }

    /* ───────────────────────── Save ───────────────────────── */

    public function save(ProfileService $service)
    {
        $isNew = ! $this->profile?->exists;
        abort_unless(auth()->user()->can($isNew ? 'profile.create' : 'profile.edit'), 403);

        $this->validate($this->rules(), $this->messages(), $this->validationAttributes());

        if ($this->canManageLogin() && $this->loginEnabled && ! $this->loginAllowed && ! $this->profile?->user) {
            $this->addError('loginEnabled', 'None of the selected profile types allows login.');

            return null;
        }

        $data = [
            'kind' => $this->kind,
            'display_name' => $this->display_name,
            'first_name' => $this->kind === Kind::INDIVIDUAL->value ? $this->first_name : null,
            'last_name' => $this->kind === Kind::INDIVIDUAL->value ? $this->last_name : null,
            'company_name' => $this->company_name,
            'designation' => $this->designation,
            'email' => $this->email,
            'country_code' => $this->phone !== '' ? $this->country_code : null,
            'phone' => $this->phone,
            'alt_country_code' => $this->alt_phone !== '' ? $this->alt_country_code : null,
            'alt_phone' => $this->alt_phone,
            'website' => $this->website,
            'gender' => $this->kind === Kind::INDIVIDUAL->value ? $this->gender : null,
            'date_of_birth' => $this->kind === Kind::INDIVIDUAL->value ? ($this->date_of_birth ?: null) : null,
            'identity_number' => $this->identity_number,
            'tax_number' => $this->tax_number,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'city' => $this->city,
            'state' => $this->state,
            'postal_code' => $this->postal_code,
            'country' => $this->country,
            'avatar_id' => $this->avatar_id,
            'notes' => $this->notes,
            'status' => $this->status,
        ];

        $types = collect($this->selectedTypes)
            ->mapWithKeys(fn ($id) => [(int) $id => $this->meta[$id] ?? []])
            ->all();

        try {
            $profile = DB::transaction(function () use ($service, $data, $types, $isNew) {
                $profile = $isNew
                    ? $service->create($data, $types)
                    : $service->update($this->profile, $data, $types);

                if ($this->canManageLogin()) {
                    $this->applyLogin($service, $profile);
                }

                return $profile;
            });
        } catch (InvalidArgumentException $e) {
            $this->addError('loginEnabled', $e->getMessage());

            return null;
        }

        if ($isNew) {
            session()->flash('toast', ['type' => 'success', 'message' => "\"{$profile->display_name}\" created"]);

            return $this->redirectRoute('admin.profiles.edit', ['profile' => $profile->uuid]);
        }

        $this->profile = $profile->fresh(['types', 'user.roles', 'user.panels']);
        $this->fillFromProfile();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Profile saved']);

        return null;
    }

    protected function applyLogin(ProfileService $service, Profile $profile): void
    {
        $profile->load('types', 'user');
        $user = $profile->user;

        if (! $this->loginEnabled) {
            if ($user && ($user->status?->isActive() ?? true)) {
                $service->disableLogin($profile);
            }

            return;
        }

        if (! $user && $this->loginMode === 'existing') {
            $linkUser = User::findOrFail((int) $this->linkUserId);
            $service->linkUser($profile, $linkUser);
            $profile->setRelation('user', $linkUser);

            $service->enableLogin($profile, [
                'email' => $linkUser->email,
                'role' => $this->loginRole ?: null,
                'panel_ids' => array_map('intval', $this->loginPanels),
            ]);

            return;
        }

        $service->enableLogin($profile, [
            'email' => $this->loginEmail,
            'password' => $this->loginPassword ?: null,
            'send_invite' => ! $user && $this->loginSendInvite && $this->loginPassword === '',
            'role' => $this->loginRole ?: null,
            'panel_ids' => array_map('intval', $this->loginPanels),
        ]);
    }

    /* ───────────────────────── Extra actions (edit mode) ───────────────────────── */

    public function sendResetLink(ProfileService $service): void
    {
        abort_unless($this->canManageLogin(), 403);
        $user = $this->profile?->user;
        if (! $user) {
            return;
        }

        $service->sendPasswordLink($user);
        $this->dispatch('toast', ['type' => 'success', 'message' => "Password link sent to {$user->email}"]);
    }

    public function unlinkUser(ProfileService $service): void
    {
        abort_unless($this->canManageLogin(), 403);
        if (! $this->profile?->user || $this->isSuperadminLogin) {
            return;
        }

        $service->unlinkUser($this->profile);
        $this->profile = $this->profile->fresh(['types', 'user.roles', 'user.panels']);
        $this->fillFromProfile();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'User account unlinked']);
    }

    public function toggleAssignment(int $typeId, ProfileService $service): void
    {
        abort_unless(auth()->user()->can('profile.edit'), 403);
        $assignment = $this->profile?->assignments()->where('profile_type_id', $typeId)->first();
        if (! $assignment) {
            return;
        }

        $service->setAssignmentActive($assignment, ! $assignment->is_active);
        $this->profile->load('types');
        unset($this->availableTypes, $this->selectedTypeModels);

        $this->dispatch('toast', ['type' => 'success', 'message' => $assignment->is_active ? 'Type re-activated' : 'Type marked inactive']);
    }

    /* ───────────────────────── Validation ───────────────────────── */

    protected function rules(): array
    {
        $userId = $this->profile?->user_id;

        $rules = [
            'kind' => ['required', Rule::in(Kind::values())],
            'first_name' => [Rule::requiredIf($this->kind === Kind::INDIVIDUAL->value), 'nullable', 'string', 'max:120'],
            'last_name' => 'nullable|string|max:120',
            'company_name' => [Rule::requiredIf($this->kind === Kind::ORGANIZATION->value), 'nullable', 'string', 'max:190'],
            'display_name' => 'nullable|string|max:190',
            'designation' => 'nullable|string|max:120',
            'email' => 'nullable|email|max:190',
            'country_code' => 'nullable|required_with:phone|exists:countries,phone_code',
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9\s\-().]+$/'],
            'alt_country_code' => 'nullable|required_with:alt_phone|exists:countries,phone_code',
            'alt_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9\s\-().]+$/'],
            'website' => 'nullable|url|max:190',
            'gender' => 'nullable|exists:genders,slug',
            'date_of_birth' => 'nullable|date|before:tomorrow',
            'identity_number' => 'nullable|string|max:60',
            'tax_number' => 'nullable|string|max:60',
            'address_line_1' => 'nullable|string|max:190',
            'address_line_2' => 'nullable|string|max:190',
            'city' => 'nullable|string|max:120',
            'state' => 'nullable|string|max:120',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'nullable|exists:countries,code',
            'avatar_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:5000',
            'status' => ['required', Rule::in(Status::values())],
            'selectedTypes' => 'required|array|min:1',
            'selectedTypes.*' => 'integer|exists:profile_types,id',
        ];

        foreach ($this->selectedTypeModels as $type) {
            $rules = array_merge($rules, $type->fieldRules("meta.{$type->id}"));
        }

        if ($this->canManageLogin() && $this->loginEnabled) {
            $hasUser = (bool) $this->profile?->user;

            if (! $hasUser && $this->loginMode === 'existing') {
                $rules['linkUserId'] = ['required', Rule::exists('users', 'id')->whereNull('deleted_at'),
                    Rule::unique('profiles', 'user_id')->ignore($this->profile?->id)];
            } else {
                $rules['loginEmail'] = ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($userId)];
                $rules['loginPassword'] = [
                    Rule::requiredIf(! $hasUser && ! $this->loginSendInvite),
                    'nullable', 'string', 'min:8', 'max:190',
                ];
            }

            if (! $this->isSuperadminLogin) {
                $rules['loginRole'] = ['nullable', Rule::exists('roles', 'name'), Rule::notIn(['superadmin'])];
                $rules['loginPanels'] = 'array';
                $rules['loginPanels.*'] = 'integer|exists:panels,id';
            }
        }

        return $rules;
    }

    protected function messages(): array
    {
        return [
            'selectedTypes.required' => 'Select at least one profile type.',
            'selectedTypes.min' => 'Select at least one profile type.',
            'first_name.required' => 'First name is required for an individual.',
            'company_name.required' => 'Organization name is required.',
            'linkUserId.unique' => 'That user is already linked to another profile.',
            'loginPassword.required' => 'Set a password or choose to send an invite link.',
        ];
    }

    protected function validationAttributes(): array
    {
        $attributes = [
            'loginEmail' => 'login email',
            'loginPassword' => 'password',
            'loginRole' => 'role',
            'linkUserId' => 'user',
        ];

        foreach ($this->selectedTypeModels as $type) {
            $attributes = array_merge($attributes, $type->fieldAttributes("meta.{$type->id}"));
        }

        return $attributes;
    }

    /* ───────────────────────── Helpers ───────────────────────── */

    protected function canManageLogin(): bool
    {
        return auth()->user()->can('profile.login_manage');
    }

    protected function defaultMeta(ProfileType $type): array
    {
        return collect($type->normalizedFields())
            ->mapWithKeys(fn ($f) => [$f['key'] => $f['type'] === FieldType::CHECKBOX->value ? false : ''])
            ->all();
    }

    protected function fillFromProfile(): void
    {
        $p = $this->profile;

        $this->kind = $p->kind?->value ?? Kind::INDIVIDUAL->value;
        foreach ([
            'first_name', 'last_name', 'company_name', 'display_name', 'designation', 'email',
            'country_code', 'phone', 'alt_country_code', 'alt_phone', 'website', 'gender', 'identity_number', 'tax_number',
            'address_line_1', 'address_line_2', 'city', 'state', 'postal_code', 'country', 'notes',
        ] as $field) {
            $this->{$field} = (string) ($p->{$field} ?? '');
        }
        // Blank dial codes start at the default so a newly typed number gets one.
        $this->country_code = $this->country_code ?: (string) default_phone_code();
        $this->alt_country_code = $this->alt_country_code ?: (string) default_phone_code();
        $this->date_of_birth = $p->date_of_birth?->format('Y-m-d') ?? '';
        $this->avatar_id = $p->avatar_id;
        $this->status = $p->status?->value ?? Status::ACTIVE->value;

        $this->selectedTypes = $p->types->pluck('id')->all();
        $this->meta = [];
        foreach ($p->types as $type) {
            $this->meta[$type->id] = array_merge($this->defaultMeta($type), (array) ($type->pivot->meta ?? []));
        }

        $user = $p->user;
        $this->loginEnabled = (bool) $user && ($user->status?->isActive() ?? true);
        $this->loginMode = 'new';
        $this->loginEmail = (string) ($user?->email ?? $p->email);
        $this->loginPassword = '';
        $this->loginSendInvite = ! $user;
        $this->loginRole = (string) ($user?->roles->first()?->name ?? '');
        $this->loginPanels = $user ? $user->panels->pluck('id')->map(fn ($id) => (string) $id)->all() : [];
        $this->linkUserId = '';

        unset($this->availableTypes, $this->selectedTypeModels, $this->loginAllowed, $this->isSuperadminLogin);
    }

    public function render(): mixed
    {
        $service = app(ProfileService::class);
        $countries = Country::active()->orderBy('name')->get();

        return view('livewire.admin.profiles.profile-form', [
            'kinds' => Kind::cases(),
            'statuses' => Status::cases(),
            'genders' => Gender::active()->get(),
            'countries' => $countries->whereNotNull('phone_code')->unique('phone_code')->values(),
            'countryList' => $countries,
            'roles' => Role::where('name', '!=', 'superadmin')->orderBy('name')->pluck('name'),
            'panels' => Panel::orderBy('sort_order')->get(['id', 'name']),
            'linkableUsers' => $this->canManageLogin() && ! $this->profile?->user && $this->loginMode === 'existing'
                ? $service->linkableUsers($this->profile)
                : collect(),
        ])->layout('layouts.admin.admin');
    }
}
