<?php

namespace App\Enums;

enum StaffCancellationReason: string
{
    case Staff = 'staff';
    case CustomerRequest = 'customer_request';
    case ServiceDisruption = 'service_disruption';
    case Other = 'other';

    public function label(): string
    {
        return __('queue.staff_reasons.'.$this->value);
    }
}
