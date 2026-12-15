<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Saved issue rules (Admin → Wallets → Library), e.g. "bKash errors":
 * wrong PIN → abort, insufficient balance → abort. An action links any number
 * of sets on top of its own rules; fixing a set fixes every action using it.
 *
 * rules: [{ "match": "regex", "action": "reply|reply_option|ask_user|abort|retry|wait", … }, …]
 */
class UssdRuleSet extends Model
{
    protected $fillable = ['name', 'rules', 'note'];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    public function usedBy(): Collection
    {
        return ServiceAction::with('service:id,name')->get(['id', 'service_id', 'name', 'rule_set_ids'])
            ->filter(fn (ServiceAction $a) => in_array($this->id, array_map('intval', $a->rule_set_ids ?? []), true))
            ->values();
    }
}
