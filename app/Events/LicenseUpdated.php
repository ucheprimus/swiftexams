<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LicenseUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $institutionId;
    public $stats;

    public function __construct($institutionId, $stats)
    {
        $this->institutionId = $institutionId;
        $this->stats = $stats;
    }

    public function broadcastOn()
    {
        return new Channel('license.' . $this->institutionId);
    }

    public function broadcastAs()
    {
        return 'license.updated';
    }
}