<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A saved USSD script (Admin → Wallets → Library). Actions link it — as
 * their script, or for one customer type (type_scripts) — so fixing it once
 * fixes every action that uses it. Duplicate to change a copy only.
 *
 * steps: [{ "action": "dial|reply|wait", "value": "*247#", "expect": "regex", "final": bool }, …]
 */
class UssdScript extends Model
{
    protected $fillable = ['name', 'steps', 'note'];

    protected function casts(): array
    {
        return ['steps' => 'array'];
    }

    /** Actions using it, as their script or for a customer type. */
    public function usedBy(): Collection
    {
        return ServiceAction::with('service:id,name')->get(['id', 'service_id', 'name', 'script_id', 'type_scripts'])
            ->filter(fn (ServiceAction $a) => $a->script_id === $this->id
                || in_array($this->id, array_map('intval', array_filter($a->type_scripts ?? [], 'is_numeric')), true))
            ->values();
    }

    public function usesPin(): bool
    {
        return str_contains((string) json_encode($this->steps ?? []), '{{PIN}}');
    }
}
