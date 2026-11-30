<?php

namespace App\Services;

use App\Enums\CustomerCancellationReason;
use App\Enums\QueueOperationMode;
use App\Enums\QueueOperationReason;
use App\Enums\TicketStatus;
use App\Enums\QueueType;
use App\Enums\StaffCancellationReason;
use App\Models\QueueEvent;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class QueueService
{
    private const ARRIVAL_EXTENSION_MINUTES = 15;

    public function __construct(private readonly QueueAdmissionService $admissions)
    {
    }

    // Keep one short mutex for global numbering and operation replay across both queues.
    private function settings(): QueueSetting
    {
        return QueueSetting::query()->lockForUpdate()->findOrFail(1);
    }

    private function replay(string $operation, string $action, string $actor, ?int $user, QueueType $queueType, ?int $ticket = null): ?QueueEvent
    {
        $event = QueueEvent::where('operation_id', $operation)->first();
        if ($event && ($event->action !== $action || $event->actor !== $actor || $event->user_id !== $user || $event->queue_type !== $queueType || ($ticket !== null && $event->queue_ticket_id !== $ticket))) {
            throw ValidationException::withMessages(['action' => 'Permintaan tidak cocok. Muat ulang halaman dan coba lagi.']);
        }

        return $event;
    }

    private function event(?QueueTicket $ticket, string $action, string $operation, string $actor, ?int $user, QueueType $queueType, ?TicketStatus $from = null, ?string $reason = null, ?int $relatedTicket = null): void
    {
        QueueEvent::create(['queue_ticket_id' => $ticket?->id, 'queue_type' => $queueType, 'user_id' => $user, 'actor' => $actor, 'action' => $action,
            'from_status' => $from?->value, 'to_status' => $ticket?->status->value, 'reason' => $reason, 'operation_id' => $operation, 'related_ticket_id' => $relatedTicket]);
    }

    private function createTicket(QueueSetting $settings, array $data, string $token, QueueType $queueType): QueueTicket
    {
        $this->admissions->requireSpace($settings, $queueType);
        $serviceNumbering = $settings->serviceNumberingAvailable($queueType);
        $number = $serviceNumbering ? $settings->nextNumberFor($queueType) : $settings->next_number;
        $ticket = QueueTicket::create(['number' => $number, 'queue_order' => $settings->next_number,
            'queue_type' => $queueType, 'access_token_hash' => hash('sha256', $token),
            'customer_name' => $data['customer_name'], 'party_size' => $data['party_size'], 'phone' => $data['phone'] ?? null,
            'status' => TicketStatus::Waiting, 'joined_at' => now()]);
        $settings->increment('next_number');
        if ($serviceNumbering) {
            $settings->increment(QueueSetting::nextNumberAttribute($queueType));
        }

        return $ticket;
    }

    public function issue(array $data, string $token, string $operation, ?int $staff = null): QueueTicket
    {
        $type = $data['queue_type'] ?? null;
        $queueType = $type instanceof QueueType ? $type : (is_string($type) ? QueueType::tryFrom($type) : null);
        if (! $queueType) {
            throw ValidationException::withMessages(['queue_type' => 'Pilih jenis antrean yang valid.']);
        }

        return DB::transaction(function () use ($data, $token, $operation, $staff, $queueType) {
            $settings = $this->settings();
            $actor = $staff ? 'staff' : 'customer';
            if ($event = $this->replay($operation, 'issue', $actor, $staff, $queueType)) {
                $ticket = $event->ticket;
                // Registration retries must possess the same access secret, not just a UUID.
                if (! $ticket || ! hash_equals($ticket->access_token_hash, hash('sha256', $token))) {
                    throw ValidationException::withMessages(['action' => 'Formulir kedaluwarsa. Muat ulang halaman.']);
                }

                return $ticket;
            }
            $ticket = $this->createTicket($settings, $data, $token, $queueType);
            $this->event($ticket, 'issue', $operation, $actor, $staff, $queueType);

            return $ticket;
        }, 3);
    }

    public function callNext(string $operation, int $staff, QueueType $queueType, ?int $expectedTicketId = null): ?QueueTicket
    {
        return DB::transaction(function () use ($operation, $staff, $queueType, $expectedTicketId) {
            $settings = $this->settings();
            if ($event = $this->replay($operation, 'call', 'staff', $staff, $queueType)) {
                $this->requireExpectedCandidate($expectedTicketId, $event->queue_ticket_id);
                return $event->ticket;
            }
            $this->requireRunning($settings);
            if ($queueType === QueueType::Takeaway) {
                $this->requireTakeawayCapacity($settings);
            }
            $ticket = $this->markNextCalled($settings, $queueType, $expectedTicketId);
            // Persist empty results too: retrying an empty call must not claim a later arrival.
            $this->event($ticket, 'call', $operation, 'staff', $staff, $queueType, $ticket ? TicketStatus::Waiting : null);

            return $ticket;
        }, 3);
    }

    public function updateActiveTicketQuota(QueueType $queueType, ?int $quota, array $etaSetting = []): void
    {
        DB::transaction(function () use ($queueType, $quota, $etaSetting) {
            $settings = $this->settings();
            if (! $settings->activeTicketQuotaAvailable($queueType)) {
                throw ValidationException::withMessages(['active_ticket_quota' => 'Pengaturan kuota belum tersedia pada instalasi ini.']);
            }
            $changes = [QueueSetting::activeTicketQuotaAttribute($queueType) => $quota];
            if (array_key_exists('max_eta_minutes', $etaSetting)) {
                if (! $settings->operationsAvailable()) {
                    throw ValidationException::withMessages(['max_eta_minutes' => 'Batas perkiraan tunggu belum tersedia pada instalasi ini.']);
                }
                $changes[$queueType->value.'_max_eta_minutes'] = $etaSetting['max_eta_minutes'];
            }
            $settings->update($changes);
        }, 3);
    }

    public function updateTakeawayProcessingCapacity(?int $capacity): void
    {
        DB::transaction(function () use ($capacity) {
            $settings = $this->settings();
            if (! $settings->takeawayCapacityAvailable()) {
                throw ValidationException::withMessages(['takeaway_processing_capacity' => 'Pengaturan kapasitas layanan Bawa Pulang belum tersedia pada instalasi ini.']);
            }
            $settings->update(['takeaway_processing_capacity' => $capacity]);
        }, 3);
    }

    public function takeawayProcessingCount(): int
    {
        return QueueTicket::where('queue_type', QueueType::Takeaway)
            ->whereIn('status', [TicketStatus::Called, TicketStatus::Arrived])
            ->count();
    }

    public function takeawayCapacityState(QueueSetting $settings): array
    {
        $available = $settings->takeawayCapacityAvailable();
        $limit = $settings->takeawayProcessingCapacity();
        $processingCount = $this->takeawayProcessingCount();

        return [
            'available' => $available,
            'limit' => $limit,
            'processing_count' => $processingCount,
            'full' => $limit !== null && $processingCount >= $limit,
        ];
    }

    private function takeawayAtCapacity(QueueSetting $settings): bool
    {
        $limit = $settings->takeawayProcessingCapacity();

        return $limit !== null && $this->takeawayProcessingCount() >= $limit;
    }

    private function requireTakeawayCapacity(QueueSetting $settings): void
    {
        if ($this->takeawayAtCapacity($settings)) {
            throw ValidationException::withMessages([
                'action' => 'Kapasitas layanan Bawa Pulang sedang penuh. Selesaikan atau lewati tiket yang sedang diproses sebelum memanggil berikutnya.',
            ]);
        }
    }

    public function changeOperationMode(QueueOperationMode $mode, int $version, int $staff, ?string $reason = null, ?string $note = null): void
    {
        DB::transaction(function () use ($mode, $version, $staff, $reason, $note) {
            $settings = $this->settings();
            if (! $settings->operationsAvailable()) {
                throw ValidationException::withMessages(['mode' => 'Pengaturan operasional belum tersedia pada instalasi ini.']);
            }
            if ($version !== $settings->operations_version) {
                throw ValidationException::withMessages(['mode' => 'Status operasional sudah berubah. Periksa dasbor sebelum mengulangi tindakan.']);
            }
            $previous = $settings->operationMode();
            if ($mode === $previous) {
                return;
            }
            if ($previous === QueueOperationMode::Closed && $mode === QueueOperationMode::Paused) {
                throw ValidationException::withMessages(['mode' => 'Buka kembali antrean sebelum menjeda layanan.']);
            }

            $parsedReason = null;
            $cleanNote = null;
            if ($mode !== QueueOperationMode::Open) {
                $parsedReason = QueueOperationReason::tryFrom((string) $reason);
                if (! $parsedReason || ! $parsedReason->allowedFor($mode)) {
                    throw ValidationException::withMessages(['reason' => 'Pilih alasan yang sesuai sebelum mengubah status operasional.']);
                }
                if (is_string($note) && trim($note) !== '') {
                    $cleanNote = trim($note);
                }
            }

            $now = now()->toImmutable()->startOfSecond();
            if ($mode === QueueOperationMode::Closed) {
                $this->cancelPendingForClosure($staff, $now);
            } elseif ($mode === QueueOperationMode::Open && $settings->paused_at !== null) {
                $this->resumeArrivalDeadlines($settings->paused_at, $now);
            }
            $changes = [
                'operation_mode' => $mode,
                'operations_version' => $version + 1,
                'paused_at' => $mode === QueueOperationMode::Paused ? $now : null,
            ];
            if ($settings->operationReasonAvailable()) {
                $changes['operation_reason'] = $mode === QueueOperationMode::Open ? null : $parsedReason?->value;
                $changes['operation_note'] = $mode === QueueOperationMode::Open ? null : $cleanNote;
            }
            $settings->update($changes);
        }, 3);
    }

    public function updateOperatingHours(?string $opening, ?string $closing, ?int $cutoff): void
    {
        DB::transaction(function () use ($opening, $closing, $cutoff) {
            $settings = $this->settings();
            if (! $settings->operationsAvailable()) {
                throw ValidationException::withMessages(['restaurant_closes_at' => 'Pengaturan operasional belum tersedia pada instalasi ini.']);
            }
            $settings->update([
                'registration_opens_at' => $opening,
                'restaurant_closes_at' => $closing,
                'registration_cutoff_minutes' => $cutoff,
            ]);
        }, 3);
    }

    // Mode, ticket updates and their history use the same lock order as other writes.
    private function cancelPendingForClosure(int $staff, CarbonImmutable $now): void
    {
        QueueTicket::whereIn('status', [TicketStatus::Waiting, TicketStatus::Called])
            ->lockForUpdate()->chunkById(100, function ($tickets) use ($staff, $now) {
                foreach ($tickets as $ticket) {
                    $from = $ticket->status;
                    $ticket->update(['status' => TicketStatus::Cancelled, 'cancelled_at' => $now, 'cancellation_reason' => 'restaurant_closed']);
                    $this->event($ticket, 'close_cancel', (string) Str::uuid(), 'staff', $staff, $ticket->queue_type, $from, 'restaurant_closed');
                }
            });
    }

    private function resumeArrivalDeadlines(CarbonImmutable $pausedAt, CarbonImmutable $now): void
    {
        $seconds = max(0, $now->timestamp - $pausedAt->timestamp);
        QueueTicket::where('status', TicketStatus::Called)->where('arrival_deadline', '>', $pausedAt)
            ->lockForUpdate()->chunkById(100, function ($tickets) use ($seconds) {
                foreach ($tickets as $ticket) {
                    $ticket->update(['arrival_deadline' => $ticket->arrival_deadline->addSeconds($seconds)]);
                }
            });
    }

    private function requireRunning(QueueSetting $settings): void
    {
        if ($settings->operationMode() !== QueueOperationMode::Open) {
            throw ValidationException::withMessages(['action' => 'Antrean '.$settings->operationMode()->label().'. Lanjutkan layanan sebelum melakukan tindakan ini.']);
        }
    }

    private function requireExpectedCandidate(?int $expected, ?int $actual): void
    {
        if ($expected !== null && $expected !== $actual) {
            throw ValidationException::withMessages(['action' => 'Antrean berikutnya sudah berubah. Periksa nomor dan jumlah orang sebelum memanggil lagi.']);
        }
    }

    // The caller holds the settings lock for both manual and automatic calls.
    private function markNextCalled(QueueSetting $settings, QueueType $queueType, ?int $expectedTicketId = null): ?QueueTicket
    {
        $ticket = QueueTicket::waitingInCallOrder($queueType)->lockForUpdate()->first();
        $this->requireExpectedCandidate($expectedTicketId, $ticket?->id);
        if ($ticket) {
            $calledAt = now()->toImmutable();
            $ticket->update(['status' => TicketStatus::Called, 'called_at' => $calledAt,
                'arrival_deadline' => $calledAt->addMinutes($settings->arrivalGraceMinutesFor($queueType))]);
        }

        return $ticket;
    }

    public function transition(QueueTicket $ticket, string $action, string $operation, ?int $staff, ?string $reason = null): QueueTicket
    {
        if ($action === 'cancel' && ! $staff && ! CustomerCancellationReason::tryFrom($reason ?? '')) {
            throw ValidationException::withMessages(['reason' => 'Pilih alasan pembatalan yang tersedia.']);
        }
        return DB::transaction(function () use ($ticket, $action, $operation, $staff, $reason) {
            $settings = $this->settings();
            // Reload the persisted ticket under the same lock order; posted or stale
            // queue attributes cannot change the transition's audit/replay context.
            $ticket = QueueTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $queueType = $ticket->queue_type;
            $actor = $staff ? 'staff' : 'customer';
            if ($event = $this->replay($operation, $action, $actor, $staff, $queueType, $ticket->id)) {
                if ($action === 'cancel' && $event->reason !== $reason) {
                    throw ValidationException::withMessages(['action' => 'Alasan pembatalan berubah. Muat ulang halaman.']);
                }

                return $event->ticket;
            }
            if (in_array($action, ['arrive', 'extend', 'skip'], true)) {
                $this->requireRunning($settings);
            }
            $from = $ticket->status;
            $allowed = match ($action) {
                'arrive' => $staff && $from === TicketStatus::Called,
                'complete' => $staff && $from === TicketStatus::Arrived,
                'skip', 'extend' => $staff && $from === TicketStatus::Called,
                'cancel' => $staff ? in_array($from, [TicketStatus::Waiting, TicketStatus::Called, TicketStatus::Arrived], true) : in_array($from, [TicketStatus::Waiting, TicketStatus::Called], true),
                default => false,
            };
            if (! $allowed) {
                throw ValidationException::withMessages(['action' => 'Status antrean sudah berubah atau tindakan tidak diizinkan. Periksa status terbaru.']);
            }
            $now = now()->toImmutable();
            if (in_array($action, ['skip', 'extend'], true) && ! $ticket->arrivalWindowExpired($now)) {
                throw ValidationException::withMessages(['action' => 'Lewati atau perpanjang hanya tersedia setelah batas hadir habis.']);
            }
            if ($action === 'extend' && $ticket->deadlineExtensions()->exists()) {
                throw ValidationException::withMessages(['action' => 'Batas hadir sudah pernah diperpanjang.']);
            }
            // Legacy no-show cancellations can replay above. New no-shows use the skip action.
            if ($action === 'cancel' && $staff && ! StaffCancellationReason::tryFrom($reason ?? '')) {
                throw ValidationException::withMessages(['reason' => 'Pilih alasan pembatalan yang berlaku. Gunakan Lewati untuk pelanggan yang tidak hadir.']);
            }
            $changes = match ($action) {
                'arrive' => ['status' => TicketStatus::Arrived, 'arrived_at' => $now],
                'complete' => ['status' => TicketStatus::Completed, 'completed_at' => $now],
                'skip' => ['status' => TicketStatus::Skipped],
                'extend' => ['arrival_deadline' => $now->addMinutes(self::ARRIVAL_EXTENSION_MINUTES)],
                'cancel' => ['status' => TicketStatus::Cancelled, 'cancelled_at' => $now, 'cancellation_reason' => $reason],
            };
            $ticket->update($changes);
            $next = null;
            if ($action === 'cancel' && $actor === 'customer' && $from === TicketStatus::Called
                && $settings->operationMode() === QueueOperationMode::Open && $settings->autoCallEnabled($queueType)
                && ($queueType !== QueueType::Takeaway || ! $this->takeawayAtCapacity($settings))) {
                $next = $this->markNextCalled($settings, $queueType);
            }
            $eventReason = $action === 'skip' ? 'no_show' : ($changes['cancellation_reason'] ?? null);
            $this->event($ticket, $action, $operation, $actor, $staff, $queueType, $from, $eventReason, $next?->id);
            if ($next) {
                $this->event($next, 'auto_call', (string) Str::uuid(), 'system', null, $queueType, TicketStatus::Waiting);
            }

            return $ticket;
        }, 3);
    }

    public function giveTurn(QueueTicket $ticket, string $operation): QueueTicket
    {
        return DB::transaction(function () use ($ticket, $operation) {
            $settings = $this->settings();
            $ticket = QueueTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if ($event = $this->replay($operation, 'give_turn', 'customer', null, $ticket->queue_type, $ticket->id)) {
                return $event->ticket;
            }
            $this->requireRunning($settings);
            $this->requireWaiting($ticket);
            $followers = QueueTicket::where('queue_type', $ticket->queue_type)->where('status', TicketStatus::Waiting)
                ->where('queue_order', '>', $ticket->queue_order)->orderBy('queue_order')->orderBy('number')->limit(3)->lockForUpdate()->get();
            if ($followers->isEmpty()) {
                throw ValidationException::withMessages(['action' => 'Belum ada pelanggan menunggu di belakang Anda. Posisi tidak diubah.']);
            }
            // Rotate existing slots: ticket numbers and the other service remain untouched.
            $slot = $ticket->queue_order;
            foreach ($followers as $follower) {
                $nextSlot = $follower->queue_order;
                $follower->update(['queue_order' => $slot]);
                $slot = $nextSlot;
            }
            $ticket->update(['queue_order' => $slot]);
            $this->event($ticket, 'give_turn', $operation, 'customer', null, $ticket->queue_type, TicketStatus::Waiting, 'back_'.$followers->count());

            return $ticket;
        }, 3);
    }

    public function switchService(QueueTicket $ticket, string $sourceToken, QueueType $destination, string $operation): array
    {
        return DB::transaction(function () use ($ticket, $sourceToken, $destination, $operation) {
            $settings = $this->settings();
            $ticket = QueueTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if (! hash_equals($ticket->access_token_hash, hash('sha256', $sourceToken))) {
                throw ValidationException::withMessages(['action' => 'Tautan akses tidak cocok dengan tiket.']);
            }
            // Recover the same private redirect on retries; never store the plaintext secret.
            $token = $this->transferToken($sourceToken, $operation);
            if ($event = $this->replay($operation, 'switch_service', 'customer', null, $ticket->queue_type, $ticket->id)) {
                $replacement = $event->relatedTicket;
                if (! $replacement || $replacement->queue_type !== $destination || ! hash_equals($replacement->access_token_hash, hash('sha256', $token))) {
                    throw ValidationException::withMessages(['action' => 'Tujuan perpindahan berubah. Muat ulang halaman.']);
                }

                return ['ticket' => $replacement, 'token' => $token];
            }
            $this->requireWaiting($ticket);
            if ($destination === $ticket->queue_type) {
                throw ValidationException::withMessages(['queue_type' => 'Pilih layanan yang berbeda dari tiket saat ini.']);
            }
            $replacement = $this->createTicket($settings, $ticket->only(['customer_name', 'party_size', 'phone']), $token, $destination);
            $ticket->update(['status' => TicketStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => 'service_switch']);
            $this->event($ticket, 'switch_service', $operation, 'customer', null, $ticket->queue_type, TicketStatus::Waiting, 'service_switch', $replacement->id);

            return ['ticket' => $replacement, 'token' => $token];
        }, 3);
    }

    public function transferToken(string $sourceToken, string $operation): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new \LogicException('An application key is required for private ticket transfers.');
        }

        return hash_hmac('sha256', "queue-switch:v1\0".$sourceToken."\0".$operation, $key);
    }

    private function requireWaiting(QueueTicket $ticket): void
    {
        if ($ticket->status !== TicketStatus::Waiting) {
            throw ValidationException::withMessages(['action' => 'Pindah layanan dan beri giliran hanya tersedia saat masih menunggu. Periksa status terbaru.']);
        }
    }
}
