<section class="operations-panel" aria-labelledby="operations-title">
    <div>
        <h2 id="operations-title">Operasi restoran · {{ $operationMode->label() }}</h2>
        @if($isPaused)
            <p class="muted">Pendaftaran, panggilan, konfirmasi hadir, dan hitung mundur dijeda untuk kedua layanan.</p>
        @elseif($operationMode->value === 'closed')
            <p class="muted">Tiket Menunggu dan Dipanggil telah dibatalkan. Pelanggan yang sudah Hadir tetap dilayani.</p>
        @else
            <p class="muted">Jeda dan tutup berlaku untuk Makan di Tempat dan Bawa Pulang.</p>
        @endif
    </div>
    <div class="button-row">
        @if($operationMode->value === 'open')
            <form method="post" action="{{ route('staff.operations.mode') }}">
                @csrf
                <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                <input type="hidden" name="version" value="{{ $settings->operations_version }}">
                <input type="hidden" name="mode" value="paused">
                <button class="button secondary" data-loading-label="Menjeda…">Jeda layanan</button>
            </form>
        @else
            <form method="post" action="{{ route('staff.operations.mode') }}">
                @csrf
                <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                <input type="hidden" name="version" value="{{ $settings->operations_version }}">
                <input type="hidden" name="mode" value="open">
                <button class="button" data-loading-label="Memperbarui…">{{ $isPaused ? 'Lanjutkan layanan' : 'Buka kembali layanan' }}</button>
            </form>
        @endif
        @if($operationMode->value !== 'closed')
            <form method="post" action="{{ route('staff.operations.mode') }}"
                data-confirm="Tutup kedua layanan?" data-confirm-kind="close" data-confirm-label="Ya, tutup layanan"
                data-confirm-copy="Semua tiket Menunggu dan Dipanggil di kedua layanan akan dibatalkan. Pelanggan yang sudah Hadir tetap dilayani. Membuka kembali layanan tidak mengaktifkan tiket yang dibatalkan.">
                @csrf
                <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                <input type="hidden" name="version" value="{{ $settings->operations_version }}">
                <input type="hidden" name="mode" value="closed">
                <button class="button danger" data-loading-label="Menutup…" data-enable-confirmation disabled>Tutup layanan</button>
            </form>
        @endif
    </div>
    @if($operationMode->value !== 'closed')
        <noscript><p class="muted">Tutup layanan memerlukan JavaScript untuk konfirmasi pembatalan.</p></noscript>
    @endif
</section>
