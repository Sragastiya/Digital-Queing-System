<?php

namespace App\Enums;

enum QueueOperationMode: string
{
    case Open = 'open';
    case Paused = 'paused';
    case Closed = 'closed';

    public function label(): string
    {
        return __('queue.operation_modes.'.$this->value);
    }
}
