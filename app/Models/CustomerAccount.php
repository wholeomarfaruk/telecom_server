<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One number a customer uses with us: a mobile they recharge, a wallet
 * (bKash / Nagad … personal or agent), a meter / bill account. It may be
 * someone else's (relation: mother, father …).
 */
class CustomerAccount extends Model
{
    public const KINDS = ['mobile' => 'Mobile', 'wallet' => 'Wallet', 'bill' => 'Meter / bill'];

    public const RELATIONS = [
        'self' => 'Own', 'mother' => 'Mother', 'father' => 'Father', 'wife' => 'Wife', 'husband' => 'Husband',
        'son' => 'Son', 'daughter' => 'Daughter', 'brother' => 'Brother', 'sister' => 'Sister',
        'relative' => 'Relative', 'friend' => 'Friend', 'business' => 'Business', 'other' => 'Other',
    ];

    protected $fillable = [
        'profile_id', 'kind', 'number', 'service_id', 'product_id', 'account_type',
        'relation', 'holder_name', 'label', 'use_count', 'last_used_at',
    ];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'use_count' => 'integer'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** "bKash · personal", "DPDC prepaid meter", "Mobile". */
    public function title(): string
    {
        return match ($this->kind) {
            'wallet' => ($this->wallet?->name ?? 'Wallet') . ($this->account_type ? ' · ' . ucfirst($this->account_type) : ''),
            'bill' => $this->product?->name ?? 'Bill',
            default => 'Mobile' . ($this->account_type ? ' · ' . ucfirst($this->account_type) : ''),
        };
    }

    public function relationLabel(): string
    {
        return self::RELATIONS[$this->relation] ?? ucfirst((string) $this->relation);
    }

    /** Which kind a service's number is, and the key it is kept under. */
    public static function kindFor(?Product $product): string
    {
        return match ($product?->category) {
            'money_transfer' => 'wallet',
            'bill_payment' => 'bill',
            default => 'mobile',
        };
    }

    public static function digits(?string $number): string
    {
        $digits = preg_replace('/\D+/', '', (string) $number);

        return str_starts_with($digits, '880') && strlen($digits) === 13 ? '0' . substr($digits, 3) : $digits;
    }
}
