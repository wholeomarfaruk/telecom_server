<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A saved commission rule, used again for any shop / service:
 *   each   ৳5 (or 0.2%) on each transaction
 *   per    ৳2 per ৳1,000 of a transaction
 *   total  ৳100 for every ৳100,000 the shop does in a day / month
 */
class CommissionRule extends Model
{
    use SoftDeletes;

    public const BASES = ['per' => 'Per ৳1,000 (or other amount)', 'each' => 'Each transaction', 'total' => 'Target: every ৳1 lac of total'];
    public const PERIODS = ['day' => 'a day', 'month' => 'a month', 'always' => 'all time'];

    protected $fillable = ['name', 'basis', 'value', 'unit', 'step', 'full_steps', 'period', 'max_each', 'conditions'];

    protected function casts(): array
    {
        return ['value' => 'float', 'step' => 'float', 'max_each' => 'float', 'full_steps' => 'boolean', 'conditions' => 'array'];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(CommissionAssignment::class);
    }

    public function isTotal(): bool
    {
        return $this->basis === 'total';
    }

    /** Do the rule's conditions take this transaction? */
    public function takes(float $amount, ?string $operator = null, ?string $accountType = null): bool
    {
        $c = $this->conditions ?? [];

        return (! isset($c['min']) || $amount >= (float) $c['min'])
            && (! isset($c['max']) || $amount <= (float) $c['max'])
            && (empty($c['operators']) || in_array($operator, $c['operators'], true))
            && (empty($c['account_types']) || in_array($accountType, $c['account_types'], true));
    }

    /** Commission on one transaction (a target gives none until it is reached). */
    public function commissionFor(float $amount): float
    {
        $commission = match ($this->basis) {
            'each' => $this->unit === 'percent' ? $amount * $this->value / 100 : $this->value,
            'per' => $this->value * ($this->full_steps ? $this->stepsIn($amount) : $amount / $this->step),
            default => 0.0,
        };

        return round($this->max_each ? min($commission, $this->max_each) : $commission, 2);
    }

    /** How many full steps are in an amount. */
    public function stepsIn(float $amount): int
    {
        return $this->step > 0 ? max(0, (int) floor(round($amount / $this->step, 6))) : 0;
    }

    /** "৳2 per ৳1,000 · ৳1,000 or more · GP" */
    public function describe(): string
    {
        $value = $this->unit === 'percent' && $this->basis === 'each' ? static::number($this->value) . '%' : '৳' . static::number($this->value);
        $c = $this->conditions ?? [];
        $parts = [match ($this->basis) {
            'each' => $this->unit === 'percent' ? "{$value} of each transaction" : "{$value} on each transaction",
            'per' => "{$value} per ৳" . static::number($this->step) . ($this->full_steps ? ' (only full ones)' : ''),
            default => "{$value} for every ৳" . static::number($this->step) . ' in ' . (self::PERIODS[$this->period] ?? 'a month'),
        }];
        $min = $c['min'] ?? null;
        $max = $c['max'] ?? null;
        if ($min !== null && $max !== null) {
            $parts[] = (float) $min === (float) $max ? 'only ৳' . static::number($min) : '৳' . static::number($min) . '–' . static::number($max);
        } elseif ($min !== null) {
            $parts[] = '৳' . static::number($min) . ' or more';
        } elseif ($max !== null) {
            $parts[] = 'up to ৳' . static::number($max);
        }
        if (! empty($c['operators'])) {
            $parts[] = implode(', ', array_map(fn ($o) => \App\Livewire\Admin\Agents\AgentDetail::OPERATORS[$o] ?? $o, $c['operators']));
        }
        if (! empty($c['account_types'])) {
            $parts[] = implode(', ', array_map(fn ($t) => Transaction::ACCOUNT_TYPES[$t] ?? $t, $c['account_types']));
        }
        if ($this->max_each) {
            $parts[] = 'at most ৳' . static::number($this->max_each) . ' each';
        }

        return implode(' · ', $parts);
    }

    public static function number(mixed $v): string
    {
        $text = number_format((float) $v, 4);

        return rtrim(rtrim($text, '0'), '.');
    }
}
