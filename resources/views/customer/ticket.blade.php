@extends('layout')
@section('title', 'Antrean kamu')
@section('content')
@php
    $isTerminal = $ticket->status->isTerminal();
    $isPaused = $operationMode->value === 'paused';
    $steps = ['waiting' => 'Menunggu', 'called' => 'Dipanggil', 'arrived' => 'Hadir', 'completed' => 'Selesai'];
    $currentStep = array_search($ticket->status->value, array_keys($steps), true);
@endphp
<div data-ticket-poll="{{ route('ticket.status', ['token' => $token]) }}" data-queue-type="{{ $ticket->queue_type->value }}" data-status="{{ $ticket->status->value }}" data-operation-mode="{{ $operationMode->value }}" data-paused-at="{{ $pausedAt?->toIso8601String() }}" data-terminal="{{ $isTerminal ? 'true' : 'false' }}">
    <h1>{{ $ticket->queue_type->label() }}</h1>
    <div class="refresh-row">
        <p class="refresh-state" id="refresh-state" role="status" aria-live="polite">{{ $isTerminal ? 'Proses antrean berakhir' : '● Diperbarui otomatis' }}</p>
        @unless($isTerminal)<button type="button" class="refresh-button" data-refresh>Perbarui</button>@endunless
    </div>

    @if($ticket->status === \App\Enums\TicketStatus::Waiting)
        <section class="position-card" aria-label="Posisi dan perkiraan tunggu">
            <div><strong data-ahead>{{ $snapshot['ahead'] }}</strong><small>antrean di depan · <span data-people-ahead>{{ $snapshot['people_ahead'] }}</span> orang</small></div>
            <div><strong data-estimate>{{ $isPaused ? 'Dijeda' : \App\Services\WaitEstimateService::formatRange($snapshot['estimate_min'], $snapshot['estimate_max'], true) }}</strong><small>perkiraan tunggu</small></div>
        </section>
        @if($isPaused)
            <section class="status-guidance" aria-labelledby="paused-title">
                <h2 id="paused-title">Layanan sedang dijeda</h2>
                <p class="muted">Tiket dan posisi Anda tetap tersimpan. Panggilan akan tersedia lagi setelah staf melanjutkan layanan.</p>
            </section>
        @else
            <section class="status-guidance" aria-labelledby="near-title">
                <h2 id="near-title">{{ $snapshot['near_turn'] ? 'Giliran hampir tiba' : 'Pantau halaman ini' }}</h2>
                <p class="muted" id="near-copy">{{ $snapshot['ahead'] === 0 ? 'Anda berikutnya. Tunggu sampai staf memanggil nomor Anda.' : 'Biarkan halaman ini terbuka untuk mengetahui kapan nomor Anda dipanggil.' }}</p>
            </section>
        @endif
    @elseif($ticket->status === \App\Enums\TicketStatus::Called)
        <section class="arrival-card called-guidance">
            @if($isPaused)
                <span class="eyebrow">PANGGILAN DIJEDA</span>
                <h2>Layanan sedang dijeda</h2>
                <p>Tunggu sampai staf melanjutkan layanan. Hitung mundur dan konfirmasi kedatangan dijeda.</p>
            @else
                <h2 data-arrival-heading>{{ $ticket->arrivalWindowExpired() ? 'Hubungi staf di lokasi' : 'Datang untuk konfirmasi hadir' }}</h2>
            @endif
            @if($ticket->arrival_deadline && $isPaused && $pausedAt)
                @php($remainingSeconds = max(0, (int) ceil($pausedAt->diffInSeconds($ticket->arrival_deadline, false))))
                <div class="deadline-panel">
                    <span>Batas hadir dijeda</span>
                    <strong>{{ intdiv($remainingSeconds, 60) }} menit {{ $remainingSeconds % 60 }} detik tersisa</strong>
                </div>
            @elseif($ticket->arrival_deadline && !$isPaused)
                <div class="deadline-panel">
                    <span>Batas hadir</span>
                    <strong><time datetime="{{ $ticket->arrival_deadline->toIso8601String() }}">{{ $ticket->arrival_deadline->timezone('Asia/Makassar')->format('H.i') }} WITA</time></strong>
                    @if($deadlineExtended)<small>Batas hadir telah diperpanjang 15 menit oleh staf.</small>@endif
                    <p data-deadline="{{ $ticket->arrival_deadline->toIso8601String() }}" role="timer"></p>
                    <p data-deadline-notice class="danger-text" role="status">@if($ticket->arrivalWindowExpired())Waktu habis. Hubungi staf untuk konfirmasi kedatangan.@elseif($ticket->arrival_deadline->lte(now()->addMinutes(5)))Sisa waktu 5 menit atau kurang. Segera datang.@endif</p>
                </div>
            @endif
            @unless($isPaused)
                <p>Tunjukkan nomor <strong>{{ $ticket->displayNumber() }}</strong> kepada staf Nasi Pedas Bu Andika, Cabang Utama · Kuta.</p>
                @if(!$ticket->arrival_deadline)
                    <small>Hubungi staf untuk memastikan batas hadir Anda.</small>
                @endif
            @endunless
        </section>
    @elseif($ticket->status === \App\Enums\TicketStatus::Arrived)
        <section class="arrival-card">
            <span class="eyebrow">SUDAH DI LOKASI</span>
            <h2>Kedatangan dikonfirmasi</h2>
            <p>{{ $ticket->queue_type === \App\Enums\QueueType::DineIn ? 'Ikuti arahan staf menuju meja. Nomor akan ditandai selesai setelah Anda diarahkan ke meja.' : 'Ikuti arahan staf untuk layanan Bawa Pulang. Staf akan menandai tiket selesai setelah layanan selesai.' }}</p>
        </section>
    @elseif($ticket->status === \App\Enums\TicketStatus::Completed)
        <section class="arrival-card terminal-card">
            <span class="eyebrow">ANTREAN SELESAI</span>
            <h2>{{ $ticket->queue_type === \App\Enums\QueueType::DineIn ? 'Selamat menikmati!' : 'Layanan selesai' }}</h2>
            <p>{{ $ticket->queue_type === \App\Enums\QueueType::DineIn ? 'Anda sudah diarahkan ke meja. Proses antrean selesai.' : 'Tiket Bawa Pulang telah ditandai selesai oleh staf. Proses antrean selesai.' }}</p>
            <a class="button secondary full" href="{{ route('home') }}">Kembali ke halaman awal</a>
        </section>
    @elseif($ticket->status === \App\Enums\TicketStatus::Skipped)
        <section class="arrival-card terminal-card cancelled-guidance">
            <h2>Nomor Anda dilewati</h2>
            <p>Batas hadir terlewati. Ambil nomor baru untuk masuk kembali dari akhir antrean.</p>
            <a class="button full" href="{{ route('home') }}">Ambil nomor baru</a>
        </section>
    @else
        <section class="arrival-card terminal-card cancelled-guidance">
            <span class="eyebrow">NOMOR TIDAK AKTIF</span>
            <h2>{{ $replacement ? 'Sudah pindah layanan' : 'Antrean telah dibatalkan' }}</h2>
            @if($ticket->cancellation_reason)
                @php($customerReason = \App\Enums\CustomerCancellationReason::tryFrom($ticket->cancellation_reason))
                @php($staffReason = \App\Enums\StaffCancellationReason::tryFrom($ticket->cancellation_reason))
                @if($customerReason || ($staffReason && $staffReason->value !== 'staff'))
                    <p>Alasan pembatalan: {{ ($customerReason ?? $staffReason)->label() }}.</p>
                @else
                    <p>{{ ['customer' => 'Antrean dibatalkan oleh pelanggan.', 'staff' => 'Antrean dibatalkan oleh staf.', 'skipped' => 'Staf melewati nomor ini.', 'no_show' => 'Staf membatalkan karena batas hadir terlewati.', 'service_switch' => 'Nomor lama dinonaktifkan karena pindah layanan.', 'restaurant_closed' => 'Restoran ditutup oleh staf.'][$ticket->cancellation_reason] ?? 'Nomor ini tidak lagi aktif.' }}</p>
                @endif
            @endif
            @if($replacement)
                <p>Gunakan tiket {{ $replacement['ticket']->displayNumber() }} untuk {{ $replacement['ticket']->queue_type->label() }}. Posisi dan status terbaru ada pada tiket tersebut.</p>
                <a class="button full" href="{{ $replacement['url'] }}">Buka tiket {{ $replacement['ticket']->displayNumber() }}</a>
            @else
                <p>Nomor ini sudah keluar dari antrean. Untuk kembali, ambil nomor baru.</p>
                <a class="button full" href="{{ route('home') }}">Ambil nomor baru</a>
            @endif
        </section>
    @endif

    <section class="ticket-card {{ $ticket->status->value }}" aria-label="Tiket antrean {{ $ticket->displayNumber() }}">
        <span class="ticket-badge">{{ $ticket->status->label() }}</span>
        <p class="eyebrow">NOMOR ANTREAN · {{ $ticket->queue_type->label() }}</p>
        <strong class="ticket-number">{{ $ticket->displayNumber() }}</strong>
        <p class="ticket-person">{{ $ticket->customer_name }} · {{ $ticket->party_size }} orang</p>
        @if($ticket->status === \App\Enums\TicketStatus::Waiting)
            <div class="ticket-bottom">
                <span>Nomor terakhir dipanggil</span>
                <strong data-latest-called>{{ $snapshot['latest_called'] ?? '—' }}</strong>
            </div>
        @endif
    </section>

    @if(in_array($ticket->status, [\App\Enums\TicketStatus::Waiting, \App\Enums\TicketStatus::Called], true))
        <div class="cancel-ticket">
            <a class="button secondary full" href="{{ route('ticket.options', ['token' => $token]) }}" data-open-options>Ubah atau batalkan antrean</a>
        </div>
        <dialog id="ticket-options-dialog" aria-labelledby="ticket-options-title">
            @include('customer.partials.options')
        </dialog>
    @endif

    @if($currentStep !== false)
        <ol class="ticket-progress" aria-label="Tahap antrean">
            @foreach($steps as $value => $label)
                <li class="{{ $loop->index < $currentStep ? 'is-complete' : '' }} {{ $ticket->status->value === $value ? 'is-current' : '' }}" @if($ticket->status->value === $value) aria-current="step" @endif>
                    <span class="progress-dot" aria-hidden="true">{{ $loop->iteration }}</span>
                    <span>{{ $label }}</span>
                </li>
            @endforeach
        </ol>
    @endif

    <p class="ticket-issued">Terdaftar <time datetime="{{ $ticket->joined_at->toIso8601String() }}">{{ $ticket->joined_at->timezone('Asia/Makassar')->format('d/m/Y · H.i') }} WITA</time></p>

    @unless($ticket->status === \App\Enums\TicketStatus::Skipped)
        <details class="ticket-help">
            <summary>Simpan akses antrean</summary>
            <p>Simpan halaman ini sebagai bookmark. Tautan ini bersifat pribadi; siapa pun yang memilikinya dapat melihat dan mengubah tiket Anda. Setelah pindah layanan, simpan tautan tiket baru.</p>
        </details>
        <noscript><p class="notice">Pembaruan otomatis memerlukan JavaScript. Muat ulang halaman untuk memeriksa status terbaru.</p></noscript>
    @endunless
</div>
@endsection
