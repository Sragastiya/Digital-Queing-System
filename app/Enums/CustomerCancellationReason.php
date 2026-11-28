<?php

namespace App\Enums;

enum CustomerCancellationReason: string
{
    case TooLong = 'too_long';
    case FoundElsewhere = 'found_elsewhere';
    case PlansChanged = 'plans_changed';
    case Other = 'other';

    public function label(): string
    {
        return __('queue.customer_reasons.'.$this->value);
    }
}
