<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\User\Status;
use App\Models\File;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens;
    use HasRoles;
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;
    use LogsActivity;
    use Notifiable;
    use SoftDeletes;
    use TwoFactorAuthenticatable;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'password_set_at',
        'avatar_id',
        'phone',
        'country_code',
        'address',
        'bio',
        'gender',
        'status',
        'cover_photo_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
        'otp',
        'action_pin',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_set_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'otp_expires_at' => 'datetime',
            'status' => Status::class,
        ];
    }
    public function avatar()
    {
        return $this->belongsTo(File::class, 'avatar_id');
    }

    /**
     * Avatar thumbnail URL, falling back to a generated initials avatar.
     * Memoized per instance so topbar + sidebar share one lookup.
     */
    public function avatarUrl(): string
    {
        return once(fn () => ($this->avatar_id ? file_path($this->avatar_id, 'thumbnail') : null)
            ?? $this->initialsAvatarUrl());
    }

    public function initialsAvatarUrl(): string
    {
        return 'https://ui-avatars.com/api/?name=' . urlencode($this->name) . '&background=111827&color=ffffff&bold=true';
    }

    public function coverPhoto()
    {
        return $this->belongsTo(File::class, 'cover_photo_id');
    }

    /** "+880 01711000000" — for display. */
    public function fullPhone(): ?string
    {
        return \App\Support\PhoneNumber::display($this->country_code, $this->phone);
    }

    /** "+8801711000000" — what SMS / WhatsApp gateways receive. */
    public function phoneE164(): ?string
    {
        return phone_e164($this->country_code, $this->phone);
    }

    /** Used by notification channels that route by phone. */
    public function routeNotificationForSms(): ?string
    {
        return $this->phoneE164();
    }

    /** Browsers / devices this user has signed in on (DeviceTracker). */
    public function devices()
    {
        return $this->hasMany(Device::class);
    }

    /** Blocks targeting this account (BlockGuard). */
    public function blocks()
    {
        return $this->morphMany(Block::class, 'blockable');
    }

    /** Master profile linked to this login account (if any). */
    public function profile()
    {
        return $this->hasOne(Profile::class);
    }

    // User has many panels
    /** Shops this user works in (pivot role: manager / staff). */
    public function shops()
    {
        return $this->belongsToMany(Shop::class)->withPivot('role')->withTimestamps();
    }

    public function panels()
    {
        return $this->belongsToMany(Panel::class);
    }

    public function hasPanel(string $panelSlug): bool
    {
        if ($this->hasRole('superadmin')) {
            return true;
        }

        return $this->panels()->where('slug', $panelSlug)->exists();
    }
    //roleName
    public function roleName(): ?string
    {
        return $this->getRoleNames()->first();
    }

}
