<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** An SMS one of the shop's phones received (Admin → Phones → SMS Inbox). */
class PhoneSms extends Model
{
    protected $table = 'phone_sms';

    protected $fillable = [
        'agent_device_id', 'agent_sim_id', 'slot', 'receiver', 'sender', 'body',
        'received_at', 'read_at', 'app_sms_id', 'fingerprint', 'sms_rule_id', 'outcome', 'smsc', 'flag', 'flag_reason', 'source', 'app_package',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    public function agentDevice(): BelongsTo
    {
        return $this->belongsTo(AgentDevice::class)->withTrashed();   // a deleted phone's history too
    }

    /** The rule that understood it (null = no rule matched / not a wallet SMS). */
    public function smsRule(): BelongsTo
    {
        return $this->belongsTo(SmsRule::class);
    }

    public function sim(): BelongsTo
    {
        return $this->belongsTo(AgentSim::class, 'agent_sim_id');
    }

    /**
     * Identity of one received SMS: phone + SIM slot + sender + text (spacing
     * ignored) + the second it arrived. The same SMS sent up twice gets the
     * same fingerprint; the same text received again later does not.
     */
    public static function fingerprint(int $phoneId, ?int $slot, string $sender, string $body, Carbon|\DateTimeInterface $receivedAt): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $body));

        return hash('sha256', implode('|', [$phoneId, $slot ?? 0, mb_strtolower(trim($sender)), $text, $receivedAt->getTimestamp()]));
    }

    /** Conversation = one phone's SIM slot × one sender. */
    public function conversationKey(): string
    {
        return static::makeConversationKey($this->agent_device_id, $this->slot, $this->sender);
    }

    public static function makeConversationKey(int $phoneId, ?int $slot, string $sender): string
    {
        return $phoneId . ':' . ($slot ?? 0) . ':' . $sender;
    }

    /** @return array{0: int, 1: ?int, 2: string}|null */
    public static function parseConversationKey(string $key): ?array
    {
        $parts = explode(':', $key, 3);
        if (count($parts) !== 3 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1]) || $parts[2] === '') {
            return null;
        }

        return [(int) $parts[0], (int) $parts[1] === 0 ? null : (int) $parts[1], $parts[2]];
    }

    public function scopeInConversation(Builder $query, int $phoneId, ?int $slot, string $sender): Builder
    {
        return $query->where('agent_device_id', $phoneId)
            ->where('sender', $sender)
            ->when($slot === null, fn ($q) => $q->whereNull('slot'), fn ($q) => $q->where('slot', $slot));
    }

    /**
     * TrxID and money amounts found in the text, for quick reading:
     * ['trx' => ['ABC123XYZ'], 'amounts' => ['500.00']].
     */
    public function highlights(): array
    {
        preg_match_all('/\bTrx\s*ID\s*[:#]?\s*([A-Z0-9]{6,20})\b/i', $this->body, $trx);
        preg_match_all('/(?:Tk\.?|BDT|৳)\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu', $this->body, $amounts);

        return [
            'trx' => array_values(array_unique($trx[1] ?? [])),
            'amounts' => array_values(array_unique($amounts[1] ?? [])),
        ];
    }
}
