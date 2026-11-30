@php
    $tickets->withPath(route('staff.index'))->appends(['queue_type' => $queueType->value]);
    $operationMode = $settings->operationMode();
    $isPaused = $operationMode->value === 'paused';
    $callsBlocked = $operationMode->value !== 'open';
    $isTakeaway = $queueType === \App\Enums\QueueType::Takeaway;
    $showTakeawayCapacity = $isTakeaway && ($takeawayCapacity['available'] ?? false) && $takeawayCapacity['limit'] !== null;
    $takeawayCapacityFull = $showTakeawayCapacity && ($takeawayCapacity['full'] ?? false);
    $hasNextCallNote = $callsBlocked || $takeawayCapacityFull || ($nextWaiting && $queueType === \App\Enums\QueueType::DineIn);
    $nextCallDescribedBy = trim(
        'next-waiting'
        .($showTakeawayCapacity ? ' takeaway-capacity-status' : '')
        .($hasNextCallNote ? ' next-call-note' : '')
    );
    $boardTime = now();
    [$overdueTickets, $otherPendingTickets] = $pending->partition(fn ($ticket) => !$callsBlocked && $ticket->arrivalWindowExpired($boardTime));
@endphp
<div class="queue-switcher">
    <nav class="queue-tabs" aria-label="Jenis layanan">
        @foreach($queueTypes as $type)
            <a href="{{ route('staff.index', ['queue_type' => $type->value]) }}" class="queue-tab {{ $queueType === $type ? 'is-active' : '' }}" @if($queueType === $type) aria-current="page" @endif>
                {{ $type->label() }} · {{ $queueCounts[$type->value] ?? 0 }} menunggu
            </a>
        @endforeach
    </nav>
    <p class="queue-admission muted">
        <strong class="registration-state {{ $registrationState['blocked'] ? 'is-full' : '' }}">{{ $registrationState['label'] }}</strong>
        · {{ $registrationState['active_count'] }} tiket aktif
        @if($registrationState['quota'] !== null)
            dari kuota {{ $registrationState['quota'] }}
        @endif
        @if($registrationState['message'])
            <br>{{ $registrationState['message'] }}
        @endif
    </p>
</div>

<section class="next-call-card{{ $takeawayCapacityFull && !$callsBlocked ? ' is-capacity-full' : '' }}" aria-labelledby="next-call-title">
    <div>
        <h2 id="next-call-title">Panggilan berikutnya · {{ $queueType->label() }}</h2>
        @if($nextWaiting)
            <p class="next-waiting" id="next-waiting"><strong>{{ $nextWaiting->displayNumber() }}</strong><span>{{ $nextWaiting->party_size }} orang</span></p>
        @else
            <p class="section-copy muted" id="next-waiting">Tidak ada pelanggan yang menunggu untuk dipanggil.</p>
        @endif
        @if($showTakeawayCapacity)
            <p class="section-copy capacity-status{{ $takeawayCapacityFull ? ' is-full' : ' muted' }}" id="takeaway-capacity-status">
                <span>Sedang diproses: {{ $takeawayCapacity['processing_count'] }} dari kapasitas {{ $takeawayCapacity['limit'] }} pesanan</span>
                @if($takeawayCapacityFull)
                    <span class="capacity-badge">Penuh</span>
                @endif
            </p>
        @endif
        @if($callsBlocked)
            <p class="section-copy muted" id="next-call-note">Panggilan tidak tersedia saat layanan {{ $isPaused ? 'dijeda' : 'ditutup' }}. <a href="#operations-title">Lihat kontrol layanan</a></p>
        @elseif($takeawayCapacityFull)
            <p class="section-copy danger-text" id="next-call-note">Kapasitas layanan Bawa Pulang sedang penuh. Selesaikan atau lewati tiket aktif terlebih dahulu sebelum memanggil berikutnya.</p>
        @elseif($nextWaiting && $queueType === \App\Enums\QueueType::DineIn)
            <p class="section-copy muted" id="next-call-note">Pastikan tersedia meja yang muat untuk rombongan ini sebelum memanggil.</p>
        @endif
    </div>
    <form method="post" action="{{ route('staff.call') }}">
        @csrf
        <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
        <input type="hidden" name="operation_id" value="{{ $operation }}">
        @if($nextWaiting)
            <input type="hidden" name="expected_ticket_id" value="{{ $nextWaiting->id }}">
        @endif
        <button class="button" data-loading-label="Memanggil…" aria-describedby="{{ $nextCallDescribedBy }}" @disabled(!$nextWaiting || $callsBlocked || $takeawayCapacityFull)>Panggil {{ $queueType->label() }}</button>
    </form>
</section>

<section class="pending-section" aria-labelledby="pending-title">
    <div class="section-heading">
        <h2 id="pending-title">Kedatangan dan layanan</h2>
        <span class="count-chip">{{ $pending->count() }} antrean</span>
    </div>
    @if($isPaused)
        <p class="muted">Batas hadir berhenti selama layanan dijeda. Pelanggan yang sudah hadir tetap dilayani.</p>
    @endif
    @if($pending->isEmpty())
        <div class="empty-state pending-empty">
            <strong>Belum ada pelanggan yang dipanggil</strong>
            <p>Pelanggan {{ $queueType->label() }} yang dipanggil akan tampil di sini sampai tiket diselesaikan.</p>
        </div>
    @else
        @if($overdueTickets->isNotEmpty())
            <section class="pending-group" aria-labelledby="overdue-title">
                <h3 id="overdue-title" class="danger-text">Batas hadir terlewati ({{ $overdueTickets->count() }})</h3>
                @foreach($overdueTickets as $ticket)
                    @include('staff.partials.pending-ticket', ['isOverdue' => true])
                @endforeach
            </section>
        @endif
        @if($otherPendingTickets->isNotEmpty())
            @if($overdueTickets->isNotEmpty())
                <h3>Antrean aktif lainnya</h3>
            @endif
            @foreach($otherPendingTickets as $ticket)
                @include('staff.partials.pending-ticket', ['isOverdue' => false])
            @endforeach
        @endif
    @endif
</section>

@if($settings->operationsAvailable())
    @include('staff.partials.operations')
@endif
<div class="metrics">
    @foreach(['waiting' => 'Menunggu', 'called' => 'Dipanggil', 'arrived' => 'Hadir', 'completed' => 'Selesai'] as $status => $label)
        <section class="metric metric-{{ $status }}">
            <h2>{{ $label }}</h2>
            <strong>{{ $counts[$status] ?? 0 }}</strong>
            <small>{{ $status === 'completed' ? 'total sejak awal' : 'antrean aktif' }}</small>
        </section>
    @endforeach
</div>

<section class="queue-list" aria-labelledby="queue-list-title">
    <div class="list-heading">
        <h2 id="queue-list-title">Antrean {{ $queueType->label() }}</h2>
        <div class="button-row">
            @if($registrationState['blocked'])
                <button class="button secondary" type="button" disabled>+ Tambah antrean</button>
            @else
                <a class="button secondary" href="{{ route('staff.create', ['queue_type' => $queueType->value]) }}">+ Tambah antrean</a>
            @endif
        </div>
    </div>

    <form method="get" action="{{ route('staff.index') }}" class="filters">
        <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
        <div class="filter-search">
            <label for="search">Cari antrean</label>
            <input id="search" name="q" value="{{ request('q') }}" placeholder="Cari di antrean {{ $queueType->label() }}" maxlength="120" type="search">
        </div>
        <div class="filter-status">
            <label for="filter-status">Status</label>
            <select id="filter-status" name="status">
                <option value="">Semua status</option>
                @foreach(\App\Enums\TicketStatus::cases() as $case)
                    <option value="{{ $case->value }}" @selected(request('status') === $case->value)>{{ $case->label() }}</option>
                @endforeach
            </select>
        </div>
        <button class="button secondary">Terapkan</button>
        @if(request()->filled('q') || request()->filled('status'))
            <a class="filter-reset" href="{{ route('staff.index', ['queue_type' => $queueType->value]) }}">Hapus filter</a>
        @endif
    </form>

    <div class="table-scroll" tabindex="0" role="region" aria-label="Daftar antrean pelanggan">
        <table class="queue-table">
            <caption class="sr-only">Daftar antrean pelanggan. Waktu ditampilkan dalam WITA.</caption>
            <thead><tr><th scope="col">Nomor</th><th scope="col">Nama pelanggan</th><th scope="col">Orang</th><th scope="col">Daftar</th><th scope="col">Status</th><th scope="col">Tindakan</th></tr></thead>
            <tbody>
                @forelse($tickets as $ticket)
                    @php($isOverdue = !$callsBlocked && $ticket->arrivalWindowExpired($boardTime))
                    <tr>
                        <td data-label="Nomor"><strong class="table-number">{{ $ticket->displayNumber() }}</strong></td>
                        <td data-label="Pelanggan"><span class="table-person">{{ $ticket->customer_name }}</span>@if($ticket->phone)<small class="phone">{{ $ticket->phone }}</small>@endif</td>
                        <td data-label="Jumlah orang">{{ $ticket->party_size }}</td>
                        <td data-label="Terdaftar"><time datetime="{{ $ticket->joined_at->toIso8601String() }}">{{ $ticket->joined_at->timezone('Asia/Makassar')->format('d/m H.i') }}</time></td>
                        <td data-label="Status">
                            <span class="status-badge {{ $ticket->status->value }}">{{ $ticket->status->label() }}</span>
                            @if($isPaused && $ticket->status === \App\Enums\TicketStatus::Called)
                                <small class="ticket-status-note">Batas hadir dijeda</small>
                            @elseif($isOverdue)
                                <small class="ticket-status-note danger-text">Waktu habis</small>
                            @endif
                        </td>
                        <td data-label="Tindakan" class="table-actions">
                            @include('staff.partials.actions', ['compact' => false, 'isOverdue' => $isOverdue])
                            @include('staff.partials.details')
                        </td>
                    </tr>
                @empty
                    <tr class="empty-row"><td colspan="6" class="empty-state">
                        @if($tickets->total() > 0)
                            <strong>Halaman ini tidak memiliki antrean</strong>
                            <p><a href="{{ route('staff.index', array_merge(request()->only('q', 'status'), ['queue_type' => $queueType->value])) }}">Kembali ke halaman pertama</a></p>
                        @elseif(request()->filled('q') || request()->filled('status'))
                            <strong>Tidak ada antrean yang cocok</strong>
                            <p>Coba nama, nomor, atau status lainnya. <a href="{{ route('staff.index', ['queue_type' => $queueType->value]) }}">Hapus filter</a></p>
                        @else
                            <strong>Belum ada antrean {{ $queueType->label() }}</strong>
                            <p>Antrean akan muncul setelah pelanggan mendaftar.@unless($registrationState['blocked']) Anda juga dapat <a href="{{ route('staff.create', ['queue_type' => $queueType->value]) }}">menambahkan pelanggan</a>.@endunless</p>
                        @endif
                    </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <nav class="pagination" aria-label="Halaman daftar antrean">
        <span>{{ $tickets->count() ? $tickets->firstItem().'–'.$tickets->lastItem() : '0' }} dari {{ $tickets->total() }} antrean · WITA</span>
        @if($tickets->hasPages())
            <div>
                @if($tickets->previousPageUrl())<a href="{{ $tickets->previousPageUrl() }}" rel="prev">← Sebelumnya</a>@else<span class="pagination-disabled">← Sebelumnya</span>@endif
                <span class="page-number">{{ $tickets->currentPage() }} / {{ $tickets->lastPage() }}</span>
                @if($tickets->hasMorePages())<a href="{{ $tickets->nextPageUrl() }}" rel="next">Berikutnya →</a>@else<span class="pagination-disabled">Berikutnya →</span>@endif
            </div>
        @endif
    </nav>
</section>
