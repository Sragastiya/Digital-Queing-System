<?php

namespace App\Services;

use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueTicket;
use Carbon\CarbonImmutable;

class HourlySummaryService
{
    public const TIMEZONE = 'Asia/Makassar';

    public function forDate(string $witaDate, ?QueueType $queueType = null, bool $includeEmptyHours = false): array
    {
        $dayStartWita = CarbonImmutable::createFromFormat('!Y-m-d', $witaDate, self::TIMEZONE);
        $dayEndWita = $dayStartWita->endOfDay();

        $query = QueueTicket::query()
            ->select(['queue_type', 'status', 'party_size', 'joined_at'])
            ->where('joined_at', '>=', $dayStartWita->utc())
            ->where('joined_at', '<=', $dayEndWita->utc());

        if ($queueType !== null) {
            $query->where('queue_type', $queueType->value);
        }

        $buckets = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $buckets[$hour] = [
                'hour' => $hour,
                'label' => sprintf('%02d.00–%02d.00 WITA', $hour, $hour + 1),
                'short_label' => sprintf('%02d.00', $hour),
                'total' => 0,
                'dine_in' => 0,
                'takeaway' => 0,
                'people' => 0,
                'active' => 0,
                'completed' => 0,
                'skipped' => 0,
                'cancelled' => 0,
                'bar_percent' => 0,
            ];
        }

        $totals = [
            'total' => 0,
            'dine_in' => 0,
            'takeaway' => 0,
            'people' => 0,
            'active' => 0,
            'completed' => 0,
            'skipped' => 0,
            'cancelled' => 0,
        ];

        foreach ($query->cursor() as $ticket) {
            $hour = $ticket->joined_at->setTimezone(self::TIMEZONE)->hour;
            $typeKey = $ticket->queue_type->value;
            $statusKey = match ($ticket->status) {
                TicketStatus::Completed => 'completed',
                TicketStatus::Skipped => 'skipped',
                TicketStatus::Cancelled => 'cancelled',
                default => 'active',
            };

            $buckets[$hour]['total']++;
            $buckets[$hour][$typeKey]++;
            $buckets[$hour]['people'] += $ticket->party_size;
            $buckets[$hour][$statusKey]++;

            $totals['total']++;
            $totals[$typeKey]++;
            $totals['people'] += $ticket->party_size;
            $totals[$statusKey]++;
        }

        $maxTotal = max(array_column($buckets, 'total'));
        $peakHour = null;
        $activeHoursCount = 0;

        foreach ($buckets as &$bucket) {
            if ($bucket['total'] > 0) {
                $activeHoursCount++;
            }
            $bucket['bar_percent'] = $maxTotal > 0 ? (int) round(($bucket['total'] / $maxTotal) * 100) : 0;
        }
        unset($bucket);

        if ($maxTotal > 0) {
            $tied = array_values(array_filter($buckets, fn (array $bucket) => $bucket['total'] === $maxTotal));
            $peakHour = [
                'hour' => $tied[0]['hour'],
                'label' => $tied[0]['label'],
                'total' => $maxTotal,
                'tied_hours' => array_column($tied, 'label'),
            ];
        }

        $hours = $includeEmptyHours
            ? array_values($buckets)
            : array_values(array_filter($buckets, fn (array $bucket) => $bucket['total'] > 0));

        return [
            'date' => $dayStartWita->format('Y-m-d'),
            'date_label' => $dayStartWita->locale('id')->translatedFormat('l, j F Y'),
            'timezone' => 'WITA',
            'queue_type' => $queueType?->value,
            'queue_label' => $queueType?->label() ?? 'Semua layanan',
            'include_empty_hours' => $includeEmptyHours,
            'totals' => $totals,
            'peak_hour' => $peakHour,
            'active_hours_count' => $activeHoursCount,
            'hours' => $hours,
        ];
    }
}
