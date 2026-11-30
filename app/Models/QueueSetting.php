<?php

namespace App\Models;

use App\Enums\QueueOperationMode;
use App\Enums\QueueOperationReason;
use App\Enums\QueueType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class QueueSetting extends Model
{
    protected $guarded = ['id'];

    public $incrementing = false;

    protected function casts(): array
    {
        return ['next_number' => 'integer', 'next_dine_in_number' => 'integer', 'next_takeaway_number' => 'integer',
            'arrival_grace_minutes' => 'integer', 'estimate_interval_minutes' => 'integer',
            'dine_in_seed_minutes' => 'float', 'takeaway_seed_minutes' => 'float',
            'dine_in_active_ticket_quota' => 'integer', 'takeaway_active_ticket_quota' => 'integer',
            'takeaway_processing_capacity' => 'integer',
            'near_turn_threshold' => 'integer', 'auto_call_dine_in' => 'boolean', 'auto_call_takeaway' => 'boolean',
            'operation_mode' => QueueOperationMode::class, 'operations_version' => 'integer',
            'paused_at' => 'immutable_datetime', 'registration_cutoff_minutes' => 'integer',
            'dine_in_max_eta_minutes' => 'integer', 'takeaway_max_eta_minutes' => 'integer'];
    }

    public function operationsAvailable(): bool
    {
        return array_key_exists('operation_mode', $this->getAttributes());
    }

    public function operationMode(): QueueOperationMode
    {
        return $this->operationsAvailable() ? $this->operation_mode : QueueOperationMode::Open;
    }

    public function etaLimitMinutesFor(QueueType $queueType): ?int
    {
        return $this->operationsAvailable() ? $this->getAttribute($queueType->value.'_max_eta_minutes') : null;
    }

    public static function minutesFromMidnight(string $time): int
    {
        [$hours, $minutes] = explode(':', $time);

        return (int) $hours * 60 + (int) $minutes;
    }

    public static function operatingMinutes(string $opening, string $closing): int
    {
        return (self::minutesFromMidnight($closing) - self::minutesFromMidnight($opening) + 1440) % 1440;
    }

    public function scheduledAdmissionStatus(CarbonInterface $at): string
    {
        if (! $this->operationsAvailable() || $this->registration_opens_at === null) {
            return 'open';
        }
        $opening = $this->registration_opens_at;
        $closing = $this->restaurant_closes_at;
        $duration = self::operatingMinutes($opening, $closing);
        $localTime = $at->toImmutable()->setTimezone('Asia/Makassar')->format('H:i');
        $elapsed = self::operatingMinutes($opening, $localTime);

        return match (true) {
            $elapsed >= $duration => 'outside_hours',
            $elapsed >= $duration - $this->registration_cutoff_minutes => 'closing_soon',
            default => 'open',
        };
    }

    public function arrivalGraceMinutesFor(QueueType $queueType): int
    {
        return $queueType === QueueType::Takeaway ? 10 : $this->arrival_grace_minutes;
    }

    public static function activeTicketQuotaAttribute(QueueType $queueType): string
    {
        return $queueType->value.'_active_ticket_quota';
    }

    public function activeTicketQuotaAvailable(QueueType $queueType): bool
    {
        return array_key_exists(self::activeTicketQuotaAttribute($queueType), $this->getAttributes());
    }

    public function activeTicketQuota(QueueType $queueType): ?int
    {
        return $this->activeTicketQuotaAvailable($queueType) ? $this->getAttribute(self::activeTicketQuotaAttribute($queueType)) : null;
    }

    public static function seedAttribute(QueueType $queueType): string
    {
        return $queueType->value.'_seed_minutes';
    }

    public function seedAvailable(QueueType $queueType): bool
    {
        return array_key_exists(self::seedAttribute($queueType), $this->getAttributes());
    }

    public function seedMinutes(QueueType $queueType): ?float
    {
        if (! $this->seedAvailable($queueType)) {
            return null;
        }
        $value = $this->getAttribute(self::seedAttribute($queueType));

        return $value === null ? null : (float) $value;
    }

    public static function autoCallAttribute(QueueType $queueType): string
    {
        return 'auto_call_'.$queueType->value;
    }

    public function autoCallAvailable(QueueType $queueType): bool
    {
        return array_key_exists(self::autoCallAttribute($queueType), $this->getAttributes());
    }

    public function autoCallEnabled(QueueType $queueType): bool
    {
        return $this->autoCallAvailable($queueType) && (bool) $this->getAttribute(self::autoCallAttribute($queueType));
    }

    public static function nextNumberAttribute(QueueType $queueType): string
    {
        return 'next_'.$queueType->value.'_number';
    }

    public function serviceNumberingAvailable(QueueType $queueType): bool
    {
        return array_key_exists(self::nextNumberAttribute($queueType), $this->getAttributes());
    }

    public function nextNumberFor(QueueType $queueType): int
    {
        return $this->serviceNumberingAvailable($queueType)
            ? (int) $this->getAttribute(self::nextNumberAttribute($queueType))
            : (int) $this->next_number;
    }

    public function takeawayCapacityAvailable(): bool
    {
        return array_key_exists('takeaway_processing_capacity', $this->getAttributes());
    }

    public function takeawayProcessingCapacity(): ?int
    {
        return $this->takeawayCapacityAvailable() ? $this->takeaway_processing_capacity : null;
    }

    public function operationReasonAvailable(): bool
    {
        return array_key_exists('operation_reason', $this->getAttributes())
            && array_key_exists('operation_note', $this->getAttributes());
    }

    public function operationReason(): ?QueueOperationReason
    {
        if (! $this->operationReasonAvailable() || $this->operation_reason === null) {
            return null;
        }

        return QueueOperationReason::tryFrom((string) $this->operation_reason);
    }

    public function operationNote(): ?string
    {
        if (! $this->operationReasonAvailable()) {
            return null;
        }

        $note = $this->operation_note;

        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }
}
