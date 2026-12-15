<?php

namespace App\Models;

use App\Enums\Profile\FieldType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A kind of profile the business deals with — Customer, Employee, Vendor,
 * Owner, Patient, Student… Admins create these at runtime, so the same
 * starter kit fits any project.
 *
 * @property array|null $fields Custom field schema, see normalizedFields()
 */
class ProfileType extends Model
{
    use LogsActivity;

    protected $fillable = [
        'name',
        'plural_name',
        'slug',
        'description',
        'icon',
        'color',
        'code_prefix',
        'code_padding',
        'next_number',
        'allow_login',
        'default_role',
        'default_panel_id',
        'assign_on_registration',
        'fields',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'allow_login' => 'boolean',
            'assign_on_registration' => 'boolean',
            'is_active' => 'boolean',
            'code_padding' => 'integer',
            'next_number' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('profiles')
            ->logOnly(['name', 'slug', 'code_prefix', 'allow_login', 'default_role', 'default_panel_id', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /* ───────────────────────── Relations ───────────────────────── */

    public function profiles()
    {
        return $this->belongsToMany(Profile::class, 'profile_type_assignments')
            ->using(ProfileTypeAssignment::class)
            ->withPivot(['id', 'code', 'meta', 'is_active'])
            ->withTimestamps();
    }

    public function assignments()
    {
        return $this->hasMany(ProfileTypeAssignment::class);
    }

    public function defaultPanel()
    {
        return $this->belongsTo(Panel::class, 'default_panel_id');
    }

    /* ───────────────────────── Scopes ───────────────────────── */

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /* ───────────────────────── Helpers ───────────────────────── */

    public static function findBySlug(string $slug): ?self
    {
        return static::where('slug', $slug)->first();
    }

    public function pluralLabel(): string
    {
        return $this->plural_name ?: Str::plural($this->name);
    }

    /**
     * Reserve and return the next code for this type (e.g. CUS-00042).
     * Row-locked so concurrent creates never get the same number.
     */
    public function generateCode(): string
    {
        return DB::transaction(function () {
            $type = static::whereKey($this->getKey())->lockForUpdate()->first();

            do {
                $number = $type->next_number;
                $code = $type->formatCode($number);
                $type->next_number = $number + 1;
            } while (ProfileTypeAssignment::where('code', $code)->exists());

            $type->saveQuietly();
            $this->next_number = $type->next_number;

            return $code;
        });
    }

    public function formatCode(int $number): string
    {
        $prefix = strtoupper(trim((string) $this->code_prefix));

        return ($prefix !== '' ? $prefix . '-' : '')
            . str_pad((string) $number, max(1, (int) $this->code_padding), '0', STR_PAD_LEFT);
    }

    /**
     * Custom field definitions with defaults filled in and invalid entries dropped.
     *
     * @return array<int, array{key:string,label:string,type:string,options:array,required:bool,placeholder:?string}>
     */
    public function normalizedFields(): array
    {
        return collect($this->fields ?? [])
            ->filter(fn ($f) => ! empty($f['key']) && ! empty($f['label']) && FieldType::tryFrom($f['type'] ?? '') !== null)
            ->map(fn ($f) => [
                'key' => (string) $f['key'],
                'label' => (string) $f['label'],
                'type' => (string) $f['type'],
                'options' => array_values(array_filter(array_map('trim', (array) ($f['options'] ?? [])), 'strlen')),
                'required' => (bool) ($f['required'] ?? false),
                'placeholder' => $f['placeholder'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * Validation rules for this type's custom fields, keyed under $prefix
     * (e.g. "meta.customer").
     */
    public function fieldRules(string $prefix): array
    {
        $rules = [];

        foreach ($this->normalizedFields() as $field) {
            $type = FieldType::from($field['type']);
            $base = $field['required'] && $type !== FieldType::CHECKBOX ? ['required'] : ['nullable'];
            $rules["{$prefix}.{$field['key']}"] = array_merge($base, $type->rules($field['options']));
        }

        return $rules;
    }

    /** Human labels for validation messages. */
    public function fieldAttributes(string $prefix): array
    {
        return collect($this->normalizedFields())
            ->mapWithKeys(fn ($f) => ["{$prefix}.{$f['key']}" => $f['label']])
            ->all();
    }
}
