<?php

namespace App\Enums;

enum QueueType: string
{
    case DineIn = 'dine_in';
    case Takeaway = 'takeaway';

    public function label(): string
    {
        return __('queue.types.'.$this->value);
    }
}
