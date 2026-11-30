@php
    $activeOperationReason = $settings->operationReason();
    $activeOperationNote = $settings->operationNote();
    $pauseErrorOpen = old('mode') === 'paused' && $errors->hasAny(['reason', 'note']);
    $closeErrorOpen = old('mode') === 'closed' && $errors->hasAny(['reason', 'note']);
@endphp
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
        @if($operationMode->value !== 'open' && ($activeOperationReason || $activeOperationNote))
            <p class="operations-reason-summary">
                @if($activeOperationReason)<strong>Alasan:</strong> {{ $activeOperationReason->label() }}@endif
                @if($activeOperationNote)<span class="operations-note-text">@if($activeOperationReason) — @endif{{ $activeOperationNote }}</span>@endif
            </p>
        @endif
    </div>
    <div class="operations-actions">
        @if($operationMode->value !== 'open')
            <form method="post" action="{{ route('staff.operations.mode') }}">
                @csrf
                <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                <input type="hidden" name="version" value="{{ $settings->operations_version }}">
                <input type="hidden" name="mode" value="open">
                <button class="button" data-loading-label="Memperbarui…">{{ $isPaused ? 'Lanjutkan layanan' : 'Buka kembali layanan' }}</button>
            </form>
        @endif

        @if($operationMode->value === 'open')
            <details class="operations-action" data-detail-id="ops-pause" @if($pauseErrorOpen) open @endif>
                <summary class="button secondary">Jeda layanan</summary>
                <form method="post" action="{{ route('staff.operations.mode') }}" class="operations-form">
                    @csrf
                    <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                    <input type="hidden" name="version" value="{{ $settings->operations_version }}">
                    <input type="hidden" name="mode" value="paused">
                    <label for="pause-reason">Alasan jeda</label>
                    <select id="pause-reason" name="reason" required>
                        <option value="">Pilih alasan jeda</option>
                        @foreach($pauseReasons as $reason)
                            <option value="{{ $reason->value }}" @selected(old('mode') === 'paused' && old('reason') === $reason->value)>{{ $reason->label() }}</option>
                        @endforeach
                    </select>
                    <label for="pause-note">Catatan tambahan <span class="optional">(opsional)</span></label>
                    <input id="pause-note" name="note" type="text" maxlength="160" value="{{ old('mode') === 'paused' ? old('note') : '' }}" placeholder="Contoh: Perkiraan jeda 15 menit">
                    <button class="button secondary" data-loading-label="Menjeda…">Konfirmasi jeda layanan</button>
                </form>
            </details>
        @endif

        @if($operationMode->value !== 'closed')
            <details class="operations-action" data-detail-id="ops-close" @if($closeErrorOpen) open @endif>
                <summary class="button danger">Tutup layanan</summary>
                <form method="post" action="{{ route('staff.operations.mode') }}" class="operations-form"
                    data-confirm="Tutup kedua layanan?" data-confirm-kind="close" data-confirm-label="Ya, tutup layanan"
                    data-confirm-copy="Semua tiket Menunggu dan Dipanggil di kedua layanan akan dibatalkan. Pelanggan yang sudah Hadir tetap dilayani. Membuka kembali layanan tidak mengaktifkan tiket yang dibatalkan.">
                    @csrf
                    <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                    <input type="hidden" name="version" value="{{ $settings->operations_version }}">
                    <input type="hidden" name="mode" value="closed">
                    <label for="close-reason">Alasan penutupan</label>
                    <select id="close-reason" name="reason" required>
                        <option value="">Pilih alasan penutupan</option>
                        @foreach($closeReasons as $reason)
                            <option value="{{ $reason->value }}" @selected(old('mode') === 'closed' && old('reason') === $reason->value)>{{ $reason->label() }}</option>
                        @endforeach
                    </select>
                    <label for="close-note">Catatan tambahan <span class="optional">(opsional)</span></label>
                    <input id="close-note" name="note" type="text" maxlength="160" value="{{ old('mode') === 'closed' ? old('note') : '' }}" placeholder="Contoh: Tutup lebih awal hari ini">
                    <button class="button danger" data-loading-label="Menutup…" data-enable-confirmation disabled>Konfirmasi tutup layanan</button>
                </form>
            </details>
        @endif
    </div>
    @if($operationMode->value !== 'closed')
        <noscript><p class="muted">Tutup layanan memerlukan JavaScript untuk konfirmasi pembatalan.</p></noscript>
    @endif
</section>
