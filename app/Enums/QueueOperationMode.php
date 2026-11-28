<?php

namespace App\Enums;

enum QueueOperationMode: string
{
    case Open = 'open';
    case Paused = 'paused';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Berjalan',
            self::Paused => 'Dijeda',
            self::Closed => 'Ditutup',
        };
    }
}
