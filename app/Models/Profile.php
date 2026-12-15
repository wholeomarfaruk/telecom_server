<?php

namespace App\Models;

use App\Enums\Profile\Kind;
use App\Enums\Profile\Status;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Master profile — one record per real-world person or organization the
 * business deals with. The same profile can hold several types at once
 * (e.g. a Customer who is also a Vendor) and may or may not have a login
 * (`user_id` is nullable).
 *
 * Other modules should reference `profile_id` (e.g. orders.customer_profile_id)
 * and query with Profile::ofType('customer').
 */
class Profile extends Model
{
    /** @use HasFactory<\Database\Factories\ProfileFactory> */
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'user_id',
        'kind',
        'display_name',
        'first_name',
        'last_name',
        'company_name',
        'designation',
        'email',
        'country_code',
        'phone',
        'alt_country_code',
        'alt_phone',
        'website',
        'gender',
        'date_of_birth',
        'identity_number',
        'tax_number',
        'address_line_1',
        'address_line_2',
        'city',
        'state',
        'postal_code',
        'country',
        'avatar_id',
        'notes',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'kind' => Kind::class,
            'status' => Status::class,
            'date_of_birth' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Profile $profile) {
            $profile->uuid ??= (string) Str::uuid();
            $profile->created_by ??= auth()->id();
        });

        static::updating(function (Profile $profile) {
            if (auth()->check()) {
                $profile->updated_by = auth()->id();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('profiles')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /* ───────────────────────── Relations ───────────────────────── */

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function avatar()
    {
        return $this->belongsTo(File::class, 'avatar_id');
    }

    public function types()
    {
        return $this->belongsToMany(ProfileType::class, 'profile_type_assignments')
            ->using(ProfileTypeAssignment::class)
            ->withPivot(['id', 'code', 'meta', 'is_active'])
            ->withTimestamps();
    }

    public function assignments()
    {
        return $this->hasMany(ProfileTypeAssignment::class);
    }

    /** Numbers / wallets / meters this customer uses (own and family). */
    public function customerAccounts()
    {
        return $this->hasMany(CustomerAccount::class)->orderByDesc('last_used_at');
    }

    /** Khata lines. */
    public function customerEntries()
    {
        return $this->hasMany(CustomerEntry::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    /** + they owe us · − we owe them. */
    public function customerBalance(): float
    {
        return round((float) $this->customerEntries()->sum('amount'), 2);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /* ───────────────────────── Scopes ───────────────────────── */

    /**
     * Profiles holding (an active assignment of) the given type slug(s).
     *   Profile::ofType('customer')->get();
     *   Profile::ofType(['vendor', 'owner'])->get();
     */
    public function scopeOfType(Builder $query, string|array $slugs, bool $activeOnly = true): Builder
    {
        return $query->whereHas('assignments', function (Builder $q) use ($slugs, $activeOnly) {
            $q->whereHas('type', fn (Builder $t) => $t->whereIn('slug', (array) $slugs));
            if ($activeOnly) {
                $q->where('is_active', true);
            }
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', Status::ACTIVE->value);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->where('display_name', 'LIKE', "%{$term}%")
            ->orWhere('company_name', 'LIKE', "%{$term}%")
            ->orWhere('email', 'LIKE', "%{$term}%")
            ->orWhere('phone', 'LIKE', "%{$term}%")
            ->orWhereHas('assignments', fn (Builder $a) => $a->where('code', 'LIKE', "%{$term}%"))
        );
    }

    public function scopeWithLogin(Builder $query, bool $hasLogin = true): Builder
    {
        return $hasLogin ? $query->whereNotNull('user_id') : $query->whereNull('user_id');
    }

    /* ───────────────────────── Helpers ───────────────────────── */

    public function hasType(string $slug): bool
    {
        return $this->types->contains('slug', $slug);
    }

    public function assignmentFor(string $slug): ?ProfileTypeAssignment
    {
        return $this->types->firstWhere('slug', $slug)?->pivot;
    }

    /** Code of this profile for a type, e.g. $profile->codeFor('customer') → "CUS-00012". */
    public function codeFor(string $slug): ?string
    {
        return $this->assignmentFor($slug)?->code;
    }

    /** Custom field value, e.g. $profile->metaFor('employee', 'department'). */
    public function metaFor(string $slug, string $key, mixed $default = null): mixed
    {
        return $this->assignmentFor($slug)?->metaValue($key, $default) ?? $default;
    }

    /** Linked to a (non-deleted) user account. */
    public function hasLogin(): bool
    {
        return $this->user_id !== null && $this->user !== null;
    }

    /** Linked AND that account is currently allowed to sign in. */
    public function loginActive(): bool
    {
        return $this->hasLogin() && ($this->user->status?->isActive() ?? true);
    }

    /** Whether any of this profile's types permits a login account. */
    public function loginAllowed(): bool
    {
        return $this->types->contains(fn (ProfileType $t) => $t->allow_login);
    }

    /** "+880 01711000000" — for display. */
    public function fullPhone(): ?string
    {
        return PhoneNumber::display($this->country_code, $this->phone);
    }

    public function fullAltPhone(): ?string
    {
        return PhoneNumber::display($this->alt_country_code, $this->alt_phone);
    }

    /** "+8801711000000" — for SMS / WhatsApp / tel: links. */
    public function phoneE164(): ?string
    {
        return phone_e164($this->country_code, $this->phone);
    }

    public function fullAddress(): ?string
    {
        $parts = array_filter([
            $this->address_line_1,
            $this->address_line_2,
            $this->city,
            trim(($this->state ?? '') . ' ' . ($this->postal_code ?? '')),
            $this->country,
        ], fn ($p) => filled($p));

        return $parts ? implode(', ', $parts) : null;
    }

    public function avatarUrl(): string
    {
        return once(fn () => ($this->avatar_id ? file_path($this->avatar_id, 'thumbnail') : null)
            ?? 'https://ui-avatars.com/api/?name=' . urlencode($this->display_name) . '&background=e0e7ff&color=4338ca&bold=true');
    }
}
