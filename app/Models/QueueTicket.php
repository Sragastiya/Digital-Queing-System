<?php

namespace App\Models;

use App\Enums\TicketStatus;
use App\Enums\QueueType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QueueTicket extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['access_token_hash', 'phone'];

    protected function casts(): array
    {
        return ['status' => TicketStatus::class, 'queue_type' => QueueType::class, 'number' => 'integer', 'queue_order' => 'integer', 'party_size' => 'integer',
            'joined_at' => 'immutable_datetime', 'called_at' => 'immutable_datetime', 'arrival_deadline' => 'immutable_datetime',
            'arrived_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime'];
    }

    public function displayNumber(): string
    {
        return $this->queue_type->prefix().'-'.str_pad((string) $this->number, 3, '0', STR_PAD_LEFT);
    }

    public static function waitingInCallOrder(QueueType $queueType): Builder
    {
        return self::query()->where('queue_type', $queueType)->where('status', TicketStatus::Waiting)
            ->orderBy('queue_order')->orderBy('number');
    }

    public function events(): HasMany
    {
        return $this->hasMany(QueueEvent::class);
    }

    public function deadlineExtensions(): HasMany
    {
        return $this->events()->where('action', 'extend');
    }

    public function arrivalWindowExpired(?CarbonInterface $asOf = null): bool
    {
        return $this->status === TicketStatus::Called
            && $this->arrival_deadline !== null
            && $this->arrival_deadline->lte($asOf ?? now());
    }
}
