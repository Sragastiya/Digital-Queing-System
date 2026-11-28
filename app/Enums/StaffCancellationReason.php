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
        return match ($this) {
            self::Staff => 'Dibatalkan staf',
            self::CustomerRequest => 'Permintaan pelanggan',
            self::ServiceDisruption => 'Gangguan layanan',
            self::Other => 'Lainnya',
        };
    }
}
