<?php

namespace App\Services;

use App\Enums\CustomerCancellationReason;
use App\Enums\QueueOperationMode;
use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueEvent;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DemoQueueSeederService
{
    public const TIMEZONE = 'Asia/Makassar';

    /**
     * Populate a realistic synthetic mid-shift queue state for live demos.
     *
     * Never modifies staff accounts (users). Returns summary stats plus
     * active synthetic tokens (kept in memory unless caller writes them privately).
     *
     * @return array{
     *     total_tickets: int,
     *     dine_in_tickets: int,
     *     takeaway_tickets: int,
     *     active_links: array<int, array{number: string, service: string, status: string, name: string, token: string}>
     * }
     */
    public function seed(bool $fresh = false, ?CarbonImmutable $referenceNow = null): array
    {
        return DB::transaction(function () use ($fresh, $referenceNow) {
            if ($fresh) {
                QueueEvent::query()->delete();
                QueueTicket::query()->delete();
            }

            $settings = QueueSetting::query()->lockForUpdate()->findOrFail(1);
            $settings->update([
                'next_number' => 1,
                'next_dine_in_number' => 1,
                'next_takeaway_number' => 1,
                'arrival_grace_minutes' => 15,
                'near_turn_threshold' => 2,
                'auto_call_dine_in' => false,
                'auto_call_takeaway' => false,
                'dine_in_seed_minutes' => 4.0,
                'takeaway_seed_minutes' => 5.0,
                'dine_in_active_ticket_quota' => 20,
                'takeaway_active_ticket_quota' => 15,
                'takeaway_processing_capacity' => 3,
                'operation_mode' => QueueOperationMode::Open,
                'paused_at' => null,
                'operation_reason' => null,
                'operation_note' => null,
                'registration_opens_at' => null,
                'restaurant_closes_at' => null,
                'registration_cutoff_minutes' => null,
                'dine_in_max_eta_minutes' => null,
                'takeaway_max_eta_minutes' => null,
            ]);
            $settings->refresh();

            $now = ($referenceNow ?? now()->toImmutable())->startOfSecond();
            $dayStartUtc = $now->timezone(self::TIMEZONE)->startOfDay()->utc();

            $activeLinks = [];
            $counters = [
                'order' => 1,
                QueueType::DineIn->value => 1,
                QueueType::Takeaway->value => 1,
            ];

            $create = function (
                QueueType $type,
                string $name,
                int $partySize,
                TicketStatus $status,
                CarbonImmutable $joinedAt,
                ?CarbonImmutable $calledAt = null,
                ?CarbonImmutable $deadline = null,
                ?CarbonImmutable $arrivedAt = null,
                ?CarbonImmutable $completedAt = null,
                ?CarbonImmutable $cancelledAt = null,
                ?string $cancelReason = null,
                string $cancelActor = 'customer',
                bool $recordLink = false,
            ) use (&$counters, &$activeLinks): QueueTicket {
                $token = bin2hex(random_bytes(32));
                $number = $counters[$type->value]++;
                $order = $counters['order']++;

                $ticket = QueueTicket::create([
                    'queue_type' => $type,
                    'number' => $number,
                    'queue_order' => $order,
                    'access_token_hash' => hash('sha256', $token),
                    'customer_name' => $name,
                    'party_size' => $partySize,
                    'phone' => null,
                    'status' => $status,
                    'joined_at' => $joinedAt,
                    'called_at' => $calledAt,
                    'arrival_deadline' => $deadline,
                    'arrived_at' => $arrivedAt,
                    'completed_at' => $completedAt,
                    'cancelled_at' => $cancelledAt,
                    'cancellation_reason' => $cancelReason,
                ]);

                $this->logEvent($ticket, 'issue', 'customer', null, TicketStatus::Waiting, null, $joinedAt);

                if ($calledAt !== null) {
                    $this->logEvent($ticket, 'call', 'staff', TicketStatus::Waiting, TicketStatus::Called, null, $calledAt);
                }
                if ($arrivedAt !== null) {
                    $this->logEvent($ticket, 'arrive', 'staff', TicketStatus::Called, TicketStatus::Arrived, null, $arrivedAt);
                }
                if ($completedAt !== null) {
                    $this->logEvent($ticket, 'complete', 'staff', TicketStatus::Arrived, TicketStatus::Completed, null, $completedAt);
                }
                if ($status === TicketStatus::Skipped) {
                    $this->logEvent($ticket, 'skip', 'staff', TicketStatus::Called, TicketStatus::Skipped, 'no_show', $deadline ?? now()->toImmutable());
                }
                if ($status === TicketStatus::Cancelled && $cancelledAt !== null) {
                    $from = $calledAt !== null ? TicketStatus::Called : TicketStatus::Waiting;
                    $this->logEvent($ticket, 'cancel', $cancelActor, $from, TicketStatus::Cancelled, $cancelReason, $cancelledAt);
                }

                if ($recordLink) {
                    $activeLinks[] = [
                        'number' => $ticket->displayNumber(),
                        'service' => $type->label(),
                        'status' => $status->value,
                        'name' => $name,
                        'token' => $token,
                    ];
                }

                return $ticket;
            };

            // 1. Earlier-hour completed tickets today (populates F11 hourly chart & peak hour)
            $earlierSpecs = [
                [QueueType::DineIn, 'Demo Pagi 1', 2, 145],
                [QueueType::DineIn, 'Demo Pagi 2', 4, 132],
                [QueueType::Takeaway, 'Demo Pagi 3', 1, 128],
                [QueueType::DineIn, 'Demo Siang 1', 3, 95],
                [QueueType::Takeaway, 'Demo Siang 2', 2, 88],
                [QueueType::DineIn, 'Demo Siang 3', 2, 82],
                [QueueType::Takeaway, 'Demo Siang 4', 1, 76],
            ];
            foreach ($earlierSpecs as [$type, $name, $pax, $minsAgo]) {
                $joined = $now->subMinutes($minsAgo);
                if ($joined->lt($dayStartUtc)) {
                    continue;
                }
                $called = $joined->addMinutes(6);
                $arrived = $called->addMinutes(2);
                $completed = $arrived->addMinutes(3);
                $grace = $type === QueueType::Takeaway ? 10 : 15;
                $create($type, $name, $pax, TicketStatus::Completed, $joined, $called, $called->addMinutes($grace), $arrived, $completed);
            }

            // 2. Recent Completed Dine-in tickets (< 60m) to activate live dynamic EWMA w_DI
            $recentDineIn = [
                ['Demo Selesai M1', 2, 52, 44, 42, 39],
                ['Demo Selesai M2', 4, 46, 36, 34, 30],
                ['Demo Selesai M3', 3, 38, 24, 22, 19],
                ['Demo Selesai M4', 2, 28, 13, 11, 8],
            ];
            foreach ($recentDineIn as [$name, $pax, $joinAgo, $callAgo, $arriveAgo, $completeAgo]) {
                $joined = $now->subMinutes($joinAgo);
                $called = $now->subMinutes($callAgo);
                $arrived = $now->subMinutes($arriveAgo);
                $completed = $now->subMinutes($completeAgo);
                $create(QueueType::DineIn, $name, $pax, TicketStatus::Completed, $joined, $called, $called->addMinutes(15), $arrived, $completed);
            }

            // 3. Recent Completed Takeaway tickets (< 60m) to activate live dynamic EWMA t_TA
            $recentTakeaway = [
                ['Demo Selesai B1', 1, 44, 38, 36, 33],
                ['Demo Selesai B2', 2, 37, 32, 30, 27],
                ['Demo Selesai B3', 1, 29, 25, 23, 20],
                ['Demo Selesai B4', 1, 22, 19, 17, 14],
            ];
            foreach ($recentTakeaway as [$name, $pax, $joinAgo, $callAgo, $arriveAgo, $completeAgo]) {
                $joined = $now->subMinutes($joinAgo);
                $called = $now->subMinutes($callAgo);
                $arrived = $now->subMinutes($arriveAgo);
                $completed = $now->subMinutes($completeAgo);
                $create(QueueType::Takeaway, $name, $pax, TicketStatus::Completed, $joined, $called, $called->addMinutes(10), $arrived, $completed);
            }

            // 4. One Skipped Dine-in ticket (F7 history) and one customer-cancelled Called Takeaway ticket (D05 banner)
            $skipJoined = $now->subMinutes(40);
            $skipCalled = $now->subMinutes(27);
            $create(QueueType::DineIn, 'Demo Terlewat', 2, TicketStatus::Skipped, $skipJoined, $skipCalled, $skipCalled->addMinutes(15));

            $cancelJoined = $now->subMinutes(20);
            $cancelCalled = $now->subMinutes(12);
            $cancelAt = $now->subMinutes(7);
            $create(
                QueueType::Takeaway,
                'Demo Batal Dipanggil',
                1,
                TicketStatus::Cancelled,
                $cancelJoined,
                $cancelCalled,
                $cancelCalled->addMinutes(10),
                null,
                null,
                $cancelAt,
                CustomerCancellationReason::TooLong->value,
                'customer',
            );

            // 5. Active Dine-in tickets ready for live demo (Arrived, overdue Called, 3 Waiting)
            $create(
                QueueType::DineIn,
                'Tamu Hadir Demo',
                3,
                TicketStatus::Arrived,
                $now->subMinutes(18),
                $now->subMinutes(9),
                $now->addMinutes(6),
                $now->subMinutes(4),
                null,
                null,
                null,
                'customer',
                true,
            );
            $create(
                QueueType::DineIn,
                'Tamu Batas Habis Demo',
                2,
                TicketStatus::Called,
                $now->subMinutes(26),
                $now->subMinutes(17),
                $now->subMinutes(2),
                null,
                null,
                null,
                null,
                'customer',
                true,
            );
            $create(QueueType::DineIn, 'Keluarga Kuta Demo', 4, TicketStatus::Waiting, $now->subMinutes(10), null, null, null, null, null, null, 'customer', true);
            $create(QueueType::DineIn, 'Pasangan Wisata Demo', 2, TicketStatus::Waiting, $now->subMinutes(6), null, null, null, null, null, null, 'customer', true);
            $create(QueueType::DineIn, 'Tamu Giliran Demo', 3, TicketStatus::Waiting, $now->subMinutes(3), null, null, null, null, null, null, 'customer', true);

            // 6. Active Takeaway tickets ready for live demo (1 Called with live countdown, 2 Waiting)
            $create(
                QueueType::Takeaway,
                'Pesanan Bawa Pulang 1',
                1,
                TicketStatus::Called,
                $now->subMinutes(9),
                $now->subMinutes(2),
                $now->addMinutes(8),
                null,
                null,
                null,
                null,
                'customer',
                true,
            );
            $create(QueueType::Takeaway, 'Pesanan Bawa Pulang 2', 2, TicketStatus::Waiting, $now->subMinutes(5), null, null, null, null, null, null, 'customer', true);
            $create(QueueType::Takeaway, 'Pesanan Bawa Pulang 3', 1, TicketStatus::Waiting, $now->subMinutes(2), null, null, null, null, null, null, 'customer', true);

            $settings->update([
                'next_number' => $counters['order'],
                'next_dine_in_number' => $counters[QueueType::DineIn->value],
                'next_takeaway_number' => $counters[QueueType::Takeaway->value],
            ]);

            return [
                'total_tickets' => $counters['order'] - 1,
                'dine_in_tickets' => $counters[QueueType::DineIn->value] - 1,
                'takeaway_tickets' => $counters[QueueType::Takeaway->value] - 1,
                'active_links' => $activeLinks,
            ];
        }, 3);
    }

    private function logEvent(
        QueueTicket $ticket,
        string $action,
        string $actor,
        ?TicketStatus $from,
        TicketStatus $to,
        ?string $reason,
        CarbonImmutable $at,
    ): void {
        QueueEvent::create([
            'queue_ticket_id' => $ticket->id,
            'queue_type' => $ticket->queue_type,
            'user_id' => null,
            'actor' => $actor,
            'action' => $action,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'reason' => $reason,
            'operation_id' => (string) Str::uuid(),
            'created_at' => $at,
        ]);
    }
}
