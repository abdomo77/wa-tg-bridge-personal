<?php

namespace App\Events;

use App\Models\BridgeConnection;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class ConnectionStatusChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public BridgeConnection $bridgeConnection) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->bridgeConnection->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'connection.updated';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->bridgeConnection->id, 'status' => $this->bridgeConnection->status->value, 'version' => $this->bridgeConnection->version];
    }
}
