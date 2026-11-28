<details class="ticket-details" data-detail-id="{{ $ticket->id }}">
    <summary aria-label="Lihat detail {{ $ticket->displayNumber() }}">Lihat detail</summary>
    <dl>
        <div><dt>Jenis layanan</dt><dd>{{ $ticket->queue_type->label() }}</dd></div>
        <div><dt>Nama</dt><dd>{{ $ticket->customer_name }}</dd></div>
        <div><dt>Jumlah orang</dt><dd>{{ $ticket->party_size }} orang</dd></div>
        <div><dt>Telepon</dt><dd>{{ $ticket->phone ?: 'Tidak diisi' }}</dd></div>
        @foreach(['joined_at' => 'Terdaftar', 'called_at' => 'Dipanggil', 'arrival_deadline' => 'Batas hadir', 'arrived_at' => 'Hadir', 'completed_at' => 'Selesai', 'cancelled_at' => 'Dibatalkan'] as $field => $label)
            @if($ticket->$field)
                @if($field === 'arrival_deadline' && $isPaused && $ticket->status === \App\Enums\TicketStatus::Called)
                    <div><dt>{{ $label }}</dt><dd>Dijeda</dd></div>
                @else
                    <div><dt>{{ $label }}</dt><dd><time datetime="{{ $ticket->$field->toIso8601String() }}">{{ $ticket->$field->timezone('Asia/Makassar')->format('d/m/Y H.i') }} WITA</time></dd></div>
                @endif
            @endif
        @endforeach
        @if($ticket->status === \App\Enums\TicketStatus::Skipped)
            <div><dt>Alasan</dt><dd>Tidak hadir hingga batas waktu</dd></div>
        @elseif($ticket->cancellation_reason)
            @php($customerReason = \App\Enums\CustomerCancellationReason::tryFrom($ticket->cancellation_reason))
            @php($staffReason = \App\Enums\StaffCancellationReason::tryFrom($ticket->cancellation_reason))
            <div><dt>Alasan</dt><dd>{{ $customerReason?->label() ?? $staffReason?->label() ?? (['customer' => 'Dibatalkan pelanggan', 'skipped' => 'Dilewati, keluar antrean', 'no_show' => 'Tidak hadir melewati batas', 'service_switch' => 'Pindah layanan; nomor baru', 'restaurant_closed' => 'Restoran ditutup oleh staf'][$ticket->cancellation_reason] ?? 'Dibatalkan') }}</dd></div>
        @endif
    </dl>
</details>
