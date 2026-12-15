<?php

namespace App\Events\Agents;

use App\Models\AgentMessage;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Server → agent message on private-phone.{id}. Broadcast immediately (never
 * queued), so payloads that may later carry secrets are not written to the
 * jobs / failed_jobs tables.
 *
 * Wire format (Pusher protocol):
 *   { "event": "<type>", "channel": "private-phone.{id}",
 *     "data": "{\"msg_id\":\"…\",\"type\":\"<type>\",\"ts\":1733200000,\"attempt\":1,\"data\":{…}}" }
 */
class AgentMessageEvent implements ShouldBroadcastNow
{
    /** @param  array  $secret  added to the broadcast only (e.g. a job's wallet PIN) — never stored */
    public function __construct(public AgentMessage $message, protected array $secret = [])
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('phone.' . $this->message->agent_device_id)];
    }

    public function broadcastAs(): string
    {
        return $this->message->type;
    }

    public function broadcastWith(): array
    {
        return [
            'msg_id' => $this->message->msg_id,
            'type' => $this->message->type,
            'ts' => now()->timestamp,
            'attempt' => $this->message->attempts,
            'data' => (($this->message->payload ?? []) + $this->secret) ?: (object) [],
        ];
    }
}
