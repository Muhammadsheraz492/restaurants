<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A new kitchen ticket has been fired. Broadcast on the station's private,
 * tenant-scoped channel so every KDS watching that station gets it live.
 *
 * The presented payload is captured as a plain array (not the model) so the
 * queued broadcast never runs a tenant-scoped query outside a request context.
 */
class KitchenTicketCreated implements ShouldBroadcast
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
        return 'ticket.created';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['ticket' => $this->payload];
    }
}
