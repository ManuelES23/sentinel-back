<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;

/**
 * Cambió un proceso o un pallet de empaque: el Dashboard de cosecha vuelve a
 * consultar «empaque en vivo». Solo lleva `lote_id` y `proceso_id`.
 */
class EmpaqueEnVivoUpdated extends ModelBroadcastEvent
{
    public function broadcastAs(): string
    {
        return 'empaque-en-vivo.updated';
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("module.{$this->enterprise}.{$this->application}.cosecha"),
        ];
    }
}
