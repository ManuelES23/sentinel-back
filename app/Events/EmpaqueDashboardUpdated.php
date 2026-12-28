<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;

/**
 * Se capturó, cambió o borró algo en Empaque: el dashboard vuelve a consultar.
 * No lleva datos, solo avisa.
 */
class EmpaqueDashboardUpdated extends ModelBroadcastEvent
{
    public function broadcastAs(): string
    {
        return 'empaque-dashboard.updated';
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("module.{$this->enterprise}.{$this->application}.empaque"),
        ];
    }
}
