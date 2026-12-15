<?php

namespace App\Listeners\Agents;

use App\Services\Agents\PhoneSocketEvents;
use Laravel\Reverb\Events\ChannelRemoved;
use Throwable;

/**
 * Runs inside the Reverb server: the last connection left private-phone.{id}.
 * Same as Pusher's channel_vacated webhook — see PhoneSocketEvents.
 */
class RecordPhoneDisconnect
{
    public function handle(ChannelRemoved $event): void
    {
        try {
            app(PhoneSocketEvents::class)->channelVacated($event->channel->name());
        } catch (Throwable $e) {
            report($e);
        }
    }
}
