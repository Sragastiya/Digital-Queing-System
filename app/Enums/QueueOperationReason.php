<?php

namespace App\Enums;

enum QueueOperationReason: string
{
    case KitchenPrep = 'kitchen_prep';
    case ShortDisruption = 'short_disruption';
    case StaffBreak = 'staff_break';
    case ClosingTime = 'closing_time';
    case SoldOut = 'sold_out';
    case MajorDisruption = 'major_disruption';
    case Other = 'other';

    /**
     * @return list<self>
     */
    public static function forMode(QueueOperationMode $mode): array
    {
        return match ($mode) {
            QueueOperationMode::Paused => [
                self::KitchenPrep,
                self::ShortDisruption,
                self::StaffBreak,
                self::Other,
            ],
            QueueOperationMode::Closed => [
                self::ClosingTime,
                self::SoldOut,
                self::MajorDisruption,
                self::Other,
            ],
            QueueOperationMode::Open => [],
        };
    }

    public function allowedFor(QueueOperationMode $mode): bool
    {
        return in_array($this, self::forMode($mode), true);
    }

    public function label(): string
    {
        return __('queue.operation_reasons.'.$this->value);
    }
}
