<?php

namespace App\Services;

use App\Enums\QueueOperationMode;
use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class QueueAdmissionService
{
    private const DESCRIPTION = [
        'open' => ['Pendaftaran Buka', ''],
        'full' => ['Pendaftaran Penuh', 'Antrean penuh. Pilih layanan lain atau tunggu pendaftaran dibuka kembali.'],
        'eta_limit' => ['Pendaftaran Penuh', 'Perkiraan tunggu melebihi batas layanan ini. Pilih layanan lain atau coba lagi nanti.'],
        'paused' => ['Pendaftaran Dijeda', 'Pendaftaran kedua layanan dijeda sementara.'],
        'closed' => ['Pendaftaran Ditutup', 'Staf telah menutup pendaftaran kedua layanan.'],
        'closing_soon' => ['Pendaftaran Ditutup', 'Restoran segera tutup. Pendaftaran baru sudah ditutup.'],
        'outside_hours' => ['Pendaftaran Ditutup', 'Pendaftaran di luar jam operasional belum tersedia.'],
    ];

    public function __construct(private readonly WaitEstimateService $estimates) {}
    private function activeTickets(): Builder
    {
        return QueueTicket::query()->whereIn('status', [TicketStatus::Waiting, TicketStatus::Called, TicketStatus::Arrived]);
    }

    public function status(QueueSetting $settings, QueueType $type): array
    {
        return $this->describe($settings, $type, $this->activeTickets()->where('queue_type', $type)->count());
    }

    public function statuses(): array
    {
        $settings = QueueSetting::findOrFail(1);
        $counts = $this->activeTickets()->selectRaw('queue_type, COUNT(*) AS total')->groupBy('queue_type')->pluck('total', 'queue_type');

        $services = [];
        foreach (QueueType::cases() as $type) {
            $services[$type->value] = $this->describe($settings, $type, (int) ($counts[$type->value] ?? 0));
        }

        return $services;
    }

    private function describe(QueueSetting $settings, QueueType $type, int $activeCount): array
    {
        $quota = $settings->activeTicketQuota($type);
        $status = $this->registrationStatus($settings, $type, $activeCount);
        $label = __('queue.admission.'.$status.'.label');
        $message = __('queue.admission.'.$status.'.message');
        $isOperationalStop = in_array($status, ['paused', 'closed'], true);
        $reason = $isOperationalStop ? $settings->operationReason() : null;
        $note = $isOperationalStop ? $settings->operationNote() : null;

        return [
            'active_count' => $activeCount,
            'quota' => $quota,
            'full' => in_array($status, ['full', 'eta_limit'], true),
            'blocked' => $status !== 'open',
            'status' => $status,
            'label' => $label,
            'message' => $message,
            'operation_reason_code' => $reason?->value,
            'operation_reason' => $reason?->label(),
            'operation_note' => $note,
            'reopen_estimate' => $this->estimates->reopenEstimate($type, $settings, $status, $activeCount),
        ];
    }

    private function registrationStatus(QueueSetting $settings, QueueType $type, ?int $activeCount = null): string
    {
        $mode = $settings->operationMode();
        if ($mode !== QueueOperationMode::Open) {
            return $mode->value;
        }
        $scheduled = $settings->scheduledAdmissionStatus(now());
        if ($scheduled !== 'open') {
            return $scheduled;
        }
        $quota = $settings->activeTicketQuota($type);
        if ($quota !== null && ($activeCount ?? $this->activeTickets()->where('queue_type', $type)->count()) >= $quota) {
            return 'full';
        }
        $limit = $settings->etaLimitMinutesFor($type);
        $projected = $limit === null ? null : $this->estimates->projectedMinutesForNextApplicant($type, $settings);

        return $projected !== null && $projected > $limit ? 'eta_limit' : 'open';
    }

    // All ticket creation paths call this while holding the settings row lock.
    public function requireSpace(QueueSetting $settings, QueueType $type): void
    {
        $status = $this->registrationStatus($settings, $type);
        if ($status !== 'open') {
            $message = $status === 'full'
                ? __('queue.admission.full_service', ['service' => $type->label()])
                : __('queue.admission.'.$status.'.message');
            throw ValidationException::withMessages(['queue_type' => $message]);
        }
    }
}
