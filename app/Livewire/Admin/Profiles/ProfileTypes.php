<?php

namespace App\Livewire\Admin\Profiles;

use App\Enums\Profile\FieldType;
use App\Models\Panel;
use App\Models\ProfileType;
use App\Support\ProfileTypeAppearance;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Spatie\Permission\Models\Role;

/**
 * Admin → Profiles → Profile Types: create the kinds of profile a project
 * needs (Customer, Employee, Patient, Student…) with their own code prefix,
 * login rules and custom fields.
 */
class ProfileTypes extends Component
{
    public bool $modal = false;
    public ?int $editingId = null;

    public string $name = '';
    public string $plural_name = '';
    public string $slug = '';
    public string $description = '';
    public string $icon = 'user';
    public string $color = 'indigo';
    public string $code_prefix = '';
    public $code_padding = 5;   // untyped: an emptied number input must reach validation (Livewire would reset a typed int)
    public $next_number = 1;
    public bool $allow_login = false;
    public string $default_role = '';
    public string $default_panel_id = '';
    public bool $assign_on_registration = false;
    public bool $is_active = true;

    /** @var array<int, array{key:string,label:string,type:string,options_text:string,required:bool,placeholder:string}> */
    public array $fields = [];

    public function updatedName(string $value): void
    {
        if ($this->editingId) {
            return;
        }

        $this->slug = Str::slug($value, '_');
        $this->plural_name = Str::plural($value);
        $this->code_prefix = strtoupper(Str::substr(preg_replace('/[^A-Za-z]/', '', $value), 0, 3));
    }

    public function updatedFields($value, string $path): void
    {
        // Auto-fill a field's key from its label while the key is still blank/auto.
        if (str_ends_with($path, '.label')) {
            $i = (int) explode('.', $path)[0];
            if (($this->fields[$i]['key_auto'] ?? true) === true) {
                $this->fields[$i]['key'] = Str::slug((string) $value, '_');
            }
        }

        if (str_ends_with($path, '.key')) {
            $i = (int) explode('.', $path)[0];
            $this->fields[$i]['key_auto'] = false;
        }
    }

    public function create(): void
    {
        $this->authorizeManage();
        $this->resetForm();
        $this->modal = true;
    }

    public function edit(int $id): void
    {
        $this->authorizeManage();
        $type = ProfileType::findOrFail($id);

        $this->resetValidation();
        $this->editingId = $type->id;
        $this->name = $type->name;
        $this->plural_name = (string) $type->plural_name;
        $this->slug = $type->slug;
        $this->description = (string) $type->description;
        $this->icon = $type->icon;
        $this->color = $type->color;
        $this->code_prefix = $type->code_prefix;
        $this->code_padding = $type->code_padding;
        $this->next_number = $type->next_number;
        $this->allow_login = $type->allow_login;
        $this->default_role = (string) $type->default_role;
        $this->default_panel_id = (string) $type->default_panel_id;
        $this->assign_on_registration = $type->assign_on_registration;
        $this->is_active = $type->is_active;
        $this->fields = collect($type->normalizedFields())->map(fn ($f) => [
            'key' => $f['key'],
            'key_auto' => false,
            'label' => $f['label'],
            'type' => $f['type'],
            'options_text' => implode(', ', $f['options']),
            'required' => $f['required'],
            'placeholder' => (string) $f['placeholder'],
        ])->all();

        $this->modal = true;
    }

    public function addField(): void
    {
        $this->fields[] = [
            'key' => '',
            'key_auto' => true,
            'label' => '',
            'type' => FieldType::TEXT->value,
            'options_text' => '',
            'required' => false,
            'placeholder' => '',
        ];
    }

    public function removeField(int $index): void
    {
        unset($this->fields[$index]);
        $this->fields = array_values($this->fields);
    }

    public function moveField(int $index, int $direction): void
    {
        $target = $index + $direction;
        if (! isset($this->fields[$index], $this->fields[$target])) {
            return;
        }

        [$this->fields[$index], $this->fields[$target]] = [$this->fields[$target], $this->fields[$index]];
    }

    public function save(): void
    {
        $this->authorizeManage();

        $this->code_prefix = strtoupper(trim($this->code_prefix));

        $this->validate([
            'name' => 'required|string|max:60',
            'plural_name' => 'nullable|string|max:60',
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('profile_types', 'slug')->ignore($this->editingId)],
            'description' => 'nullable|string|max:255',
            'icon' => ['required', Rule::in(ProfileTypeAppearance::ICONS)],
            'color' => ['required', Rule::in(array_keys(ProfileTypeAppearance::COLORS))],
            'code_prefix' => 'required|string|max:10|regex:/^[A-Z0-9]+$/',
            'code_padding' => 'required|integer|min:1|max:10',
            'next_number' => 'required|integer|min:1',
            'default_role' => ['nullable', Rule::exists('roles', 'name'), Rule::notIn(['superadmin'])],
            'default_panel_id' => 'nullable|exists:panels,id',
            'fields' => 'array|max:50',
            'fields.*.label' => 'required|string|max:80',
            'fields.*.key' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'fields.*.type' => ['required', Rule::in(FieldType::values())],
            'fields.*.options_text' => 'nullable|string|max:2000',
            'fields.*.placeholder' => 'nullable|string|max:120',
        ], [
            'slug.regex' => 'Slug may contain only lowercase letters, numbers and underscores, starting with a letter.',
            'code_prefix.regex' => 'Prefix may contain only letters and numbers.',
            'fields.*.key.regex' => 'Key: lowercase letters, numbers and underscores only.',
            'fields.*.key.distinct' => 'Each field key must be unique.',
        ], [
            'fields.*.label' => 'field label',
            'fields.*.key' => 'field key',
        ]);

        foreach ($this->fields as $i => $field) {
            if ($field['type'] === FieldType::SELECT->value && $this->parseOptions($field['options_text'] ?? '') === []) {
                $this->addError("fields.{$i}.options_text", 'Add at least one option (comma separated).');

                return;
            }
        }

        $data = [
            'name' => trim($this->name),
            'plural_name' => trim($this->plural_name) ?: null,
            'slug' => $this->slug,
            'description' => trim($this->description) ?: null,
            'icon' => $this->icon,
            'color' => $this->color,
            'code_prefix' => $this->code_prefix,
            'code_padding' => (int) $this->code_padding,
            'next_number' => (int) $this->next_number,
            'allow_login' => $this->allow_login,
            'default_role' => $this->allow_login && $this->default_role !== '' ? $this->default_role : null,
            'default_panel_id' => $this->allow_login && $this->default_panel_id !== '' ? (int) $this->default_panel_id : null,
            'assign_on_registration' => $this->allow_login && $this->assign_on_registration,
            'is_active' => $this->is_active,
            'fields' => collect($this->fields)->map(fn ($f) => [
                'key' => $f['key'],
                'label' => trim($f['label']),
                'type' => $f['type'],
                'options' => $f['type'] === FieldType::SELECT->value ? $this->parseOptions($f['options_text'] ?? '') : [],
                'required' => (bool) ($f['required'] ?? false),
                'placeholder' => trim($f['placeholder'] ?? '') ?: null,
            ])->values()->all(),
        ];

        if ($this->editingId) {
            ProfileType::findOrFail($this->editingId)->update($data);
            $message = "Profile type \"{$data['name']}\" updated";
        } else {
            $data['sort_order'] = (ProfileType::max('sort_order') ?? 0) + 1;
            ProfileType::create($data);
            $message = "Profile type \"{$data['name']}\" created";
        }

        $this->modal = false;
        $this->resetForm();
        $this->dispatch('toast', ['type' => 'success', 'message' => $message]);
    }

    public function toggleActive(int $id): void
    {
        $this->authorizeManage();
        $type = ProfileType::findOrFail($id);
        $type->update(['is_active' => ! $type->is_active]);

        $this->dispatch('toast', ['type' => 'success', 'message' => $type->name . ' ' . ($type->is_active ? 'enabled' : 'disabled')]);
    }

    public function move(int $id, int $direction): void
    {
        $this->authorizeManage();
        $types = ProfileType::ordered()->get()->values();
        $index = $types->search(fn ($t) => $t->id === $id);
        $target = $index + $direction;

        if ($index === false || ! isset($types[$target])) {
            return;
        }

        $reordered = $types->all();
        [$reordered[$index], $reordered[$target]] = [$reordered[$target], $reordered[$index]];

        foreach ($reordered as $order => $type) {
            $type->updateQuietly(['sort_order' => $order + 1]);
        }
    }

    public function delete(int $id): void
    {
        $this->authorizeManage();
        $type = ProfileType::withCount('assignments')->findOrFail($id);

        if ($type->assignments_count > 0) {
            $this->dispatch('toast', ['type' => 'error', 'message' => "{$type->name} is used by {$type->assignments_count} profile(s). Deactivate it instead."]);

            return;
        }

        $name = $type->name;
        $type->delete();

        $this->dispatch('toast', ['type' => 'success', 'message' => "Profile type \"{$name}\" deleted"]);
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('profile_type.view'), 403);

        return view('livewire.admin.profiles.profile-types', [
            'types' => ProfileType::with('defaultPanel')->withCount('assignments')->ordered()->get(),
            'roles' => Role::where('name', '!=', 'superadmin')->orderBy('name')->pluck('name'),
            'panels' => Panel::orderBy('sort_order')->get(['id', 'name']),
            'fieldTypes' => FieldType::cases(),
            'icons' => ProfileTypeAppearance::ICONS,
            'colors' => array_keys(ProfileTypeAppearance::COLORS),
        ])->layout('layouts.admin.admin');
    }

    protected function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('profile_type.manage'), 403);
    }

    protected function parseOptions(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $text)), 'strlen')));
    }

    protected function resetForm(): void
    {
        $this->resetValidation();
        $this->reset([
            'editingId', 'name', 'plural_name', 'slug', 'description', 'icon', 'color',
            'code_prefix', 'code_padding', 'next_number', 'allow_login', 'default_role',
            'default_panel_id', 'assign_on_registration', 'is_active', 'fields',
        ]);
    }
}
