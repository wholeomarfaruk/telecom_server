<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A face code the customer panel's camera knows (approved, under a customer),
 * or a new face seen on a request that staff have yet to link (pending).
 * Only for quick requests: never a lock, never a way to send money.
 */
class CustomerFace extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    protected $fillable = [
        'profile_id', 'status', 'embedding', 'photo_path', 'source', 'score', 'transaction_id', 'suggested_profile_id',
        'seen', 'created_by', 'approved_by', 'approved_at', 'matches', 'last_matched_at',
    ];

    protected $hidden = ['embedding'];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
            'seen' => 'integer',
            'matches' => 'integer',
            'approved_at' => 'datetime',
            'last_matched_at' => 'datetime',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function suggested(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'suggested_profile_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? route('admin.customers.faces.photo', $this) . '?v=' . $this->updated_at?->getTimestamp() : null;
    }
}
