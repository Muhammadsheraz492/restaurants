<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A kitchen ticket changed state (started / bumped / recalled / cancelled).
 * The board replaces the ticket by id, or drops it when bumped or cancelled.
 */
class KitchenTicketUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public int $tenantId,
        public int $stationId,
        public array $payload,
    ) {
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("tenant.{$this->tenantId}.station.{$this->stationId}");
    }

    public function broadcastAs(): string
    {
        return 'ticket.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['ticket' => $this->payload];
    }
}
