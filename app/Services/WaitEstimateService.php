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

    public function reopenEstimate(QueueType $queueType, QueueSetting $settings, string $status, int $activeCount): ?array
    {
        if (! in_array($status, ['full', 'eta_limit'], true)) {
            return null;
        }

        [$rate, $source] = $this->rateFor($queueType, $settings);
        if ($rate === null) {
            return [
                'minutes' => null,
                'min_minutes' => null,
                'max_minutes' => null,
                'label' => __('queue.admission.reopen_unavailable'),
                'summary' => __('queue.admission.reopen_prefix', ['estimate' => __('queue.admission.reopen_unavailable')]),
                'reopen_at_min' => null,
                'reopen_at_max' => null,
                'wita_window' => null,
                'past_cutoff' => false,
                'source' => null,
            ];
        }

        if ($status === 'full') {
            $quota = $settings->activeTicketQuota($queueType);
            $slotsToClear = max(1, $activeCount - ($quota ?? $activeCount) + 1);
            if ($queueType === QueueType::Takeaway) {
                $rawMinutes = $slotsToClear * $rate;
            } else {
                $oldestPeople = QueueTicket::where('queue_type', QueueType::DineIn->value)
                    ->whereIn('status', [TicketStatus::Arrived, TicketStatus::Called, TicketStatus::Waiting])
                    ->orderByRaw("CASE status WHEN 'arrived' THEN 0 WHEN 'called' THEN 1 ELSE 2 END")
                    ->orderBy('queue_order')
                    ->orderBy('number')
                    ->limit($slotsToClear)
                    ->pluck('party_size')
                    ->sum();
                $rawMinutes = max(1, (int) $oldestPeople) * $rate;
            }
        } else {
            $limit = $settings->etaLimitMinutesFor($queueType) ?? 0;
            $projected = $this->projectedMinutesForNextApplicant($queueType, $settings) ?? 0.0;
            $rawMinutes = max(1.0, $projected - $limit);
        }

        $formatted = $this->formatEstimate($rawMinutes);
        $minMinutes = $formatted['min'] ?? 0;
        $maxMinutes = $formatted['max'] ?? 5;
        $nowWita = now()->toImmutable()->setTimezone('Asia/Makassar');
        $pastCutoff = $settings->operationsAvailable()
            && $settings->registration_opens_at !== null
            && $settings->scheduledAdmissionStatus($nowWita->addMinutes($minMinutes)) !== 'open';

        if ($pastCutoff) {
            return [
                'minutes' => $formatted['minutes'],
                'min_minutes' => $minMinutes,
                'max_minutes' => $maxMinutes,
                'label' => __('queue.admission.reopen_past_cutoff'),
                'summary' => __('queue.admission.reopen_past_cutoff'),
                'reopen_at_min' => null,
                'reopen_at_max' => null,
                'wita_window' => null,
                'past_cutoff' => true,
                'source' => $source,
            ];
        }

        $atMin = $nowWita->addMinutes($minMinutes);
        $atMax = $nowWita->addMinutes($maxMinutes);
        $witaWindow = $atMin->format('H.i') === $atMax->format('H.i')
            ? $atMax->format('H.i').' WITA'
            : $atMin->format('H.i').'–'.$atMax->format('H.i').' WITA';
        $label = self::formatRange($minMinutes, $maxMinutes);

        return [
            'minutes' => $formatted['minutes'],
            'min_minutes' => $minMinutes,
            'max_minutes' => $maxMinutes,
            'label' => $label,
            'summary' => __('queue.admission.reopen_with_window', ['estimate' => $label, 'window' => $witaWindow]),
            'reopen_at_min' => $atMin->toIso8601String(),
            'reopen_at_max' => $atMax->toIso8601String(),
            'wita_window' => $witaWindow,
            'past_cutoff' => false,
            'source' => $source,
        ];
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
