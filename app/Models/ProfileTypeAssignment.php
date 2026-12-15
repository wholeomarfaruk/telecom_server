<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A profile holding a profile type — carries the per-type code
 * (CUS-00001) and the values of that type's custom fields.
 */
class ProfileTypeAssignment extends Pivot
{
    protected $table = 'profile_type_assignments';

    public $incrementing = true;

    protected $fillable = [
        'profile_id',
        'profile_type_id',
        'code',
        'meta',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function profile()
    {
        return $this->belongsTo(Profile::class);
    }

    public function type()
    {
        return $this->belongsTo(ProfileType::class, 'profile_type_id');
    }

    public function metaValue(string $key, mixed $default = null): mixed
    {
        return data_get($this->meta, $key, $default);
    }
}
