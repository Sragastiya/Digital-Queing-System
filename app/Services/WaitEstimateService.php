<?php

namespace App\Services;

use App\Enums\QueueOperationMode;
use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use Illuminate\Validation\ValidationException;

class WaitEstimateService
{
    public function snapshot(QueueType $queueType, ?QueueTicket $ticket = null, ?QueueSetting $settings = null): array
    {
        if ($ticket && $ticket->queue_type !== $queueType) {
            throw ValidationException::withMessages(['queue_type' => 'Jenis antrean tidak cocok dengan tiket.']);
        }
        $settings ??= QueueSetting::findOrFail(1);
        $waiting = QueueTicket::where('queue_type', $queueType->value)->where('status', TicketStatus::Waiting);
        $count = (clone $waiting)->count();
        $peopleWaiting = (int) (clone $waiting)->sum('party_size');

        $ahead = null;
        $peopleAhead = null;
        if ($ticket && $ticket->status === TicketStatus::Waiting) {
            $aheadQuery = (clone $waiting)->where(fn ($query) => $query
                ->where('queue_order', '<', $ticket->queue_order)
                ->orWhere(fn ($tie) => $tie->where('queue_order', $ticket->queue_order)->where('number', '<', $ticket->number)));
            $ahead = (clone $aheadQuery)->count();
            $peopleAhead = (int) (clone $aheadQuery)->sum('party_size');
        }

        $latest = QueueTicket::where('queue_type', $queueType->value)->whereNotNull('called_at')
            ->orderByDesc('called_at')->orderByDesc('number')->first();

        $running = $settings->operationMode() === QueueOperationMode::Open;
        [$rate, $source] = $running ? $this->rateFor($queueType, $settings) : [null, null];
        $rawMinutes = null;
        if ($rate !== null && (! $ticket || $ahead !== null)) {
            $load = $queueType === QueueType::DineIn
                ? ($ticket ? $peopleAhead : $peopleWaiting)
                : ($ticket ? $ahead : $count);
            $rawMinutes = $load * $rate;
        }
        $estimate = $this->formatEstimate($rawMinutes);

        return [
            'queue_type' => $queueType->value,
            'queue_label' => $queueType->label(),
            'waiting_count' => $count,
            'people_waiting' => $peopleWaiting,
            'ahead' => $ahead,
            'people_ahead' => $peopleAhead,
            'estimate_minutes' => $estimate['minutes'],
            'estimate_min' => $estimate['min'],
            'estimate_max' => $estimate['max'],
            'estimate_source' => $source,
            'near_turn' => $running && $ahead !== null && $ahead <= $settings->near_turn_threshold,
            'latest_called' => $latest?->displayNumber(),
            'grace_minutes' => $settings->arrivalGraceMinutesFor($queueType),
        ];
    }

    public function projectedMinutesForNextApplicant(QueueType $queueType, QueueSetting $settings): ?float
    {
        [$rate] = $this->rateFor($queueType, $settings);
        if ($rate === null) {
            return null;
        }

        $waiting = QueueTicket::where('queue_type', $queueType)->where('status', TicketStatus::Waiting);
        $load = $queueType === QueueType::DineIn ? (int) $waiting->sum('party_size') : $waiting->count();

        return $load * $rate;
    }

    public static function formatRange(?int $min, ?int $max, bool $short = false): string
    {
        if ($min === null || $max === null) {
            return __('queue.estimate.unavailable');
        }
        $unit = $short ? __('queue.estimate.unit_short') : __('queue.estimate.unit_long');
        if ($min === 0 && $max === 0) {
            return '0 '.$unit;
        }
        if ($min === $max) {
            return '± '.$min.' '.$unit;
        }

        return $min.'–'.$max.' '.$unit;
    }

    private function rateFor(QueueType $queueType, QueueSetting $settings): array
    {
        $samples = QueueTicket::where('queue_type', $queueType->value)
            ->where('status', TicketStatus::Completed)
            ->whereNotNull('called_at')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', now()->subMinutes(60))
            ->orderByDesc('called_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->reverse()
            ->values();

        if ($samples->count() < 3) {
            $seed = $settings->seedMinutes($queueType);

            return [$seed, $seed === null ? null : 'seed'];
        }

        $observations = [];
        for ($i = 1; $i < $samples->count(); $i++) {
            $previous = $samples[$i - 1];
            $current = $samples[$i];
            $intervalMinutes = max(0.0, $previous->called_at->diffInSeconds($current->called_at, false) / 60.0);
            $observations[] = $queueType === QueueType::DineIn
                ? $intervalMinutes / max(1, (int) $previous->party_size)
                : $intervalMinutes;
        }

        $rate = $observations[0];
        for ($i = 1; $i < count($observations); $i++) {
            $rate = 0.3 * $observations[$i] + 0.7 * $rate;
        }

        return [$rate, 'dynamic'];
    }

    private function formatEstimate(?float $rawMinutes): array
    {
        if ($rawMinutes === null) {
            return ['minutes' => null, 'min' => null, 'max' => null];
        }
        if ($rawMinutes <= 0) {
            return ['minutes' => 0, 'min' => 0, 'max' => 0];
        }

        return [
            'minutes' => (int) round($rawMinutes),
            'min' => (int) (round((0.8 * $rawMinutes) / 5) * 5),
            'max' => max(5, (int) (round((1.2 * $rawMinutes) / 5) * 5)),
        ];
    }
}
