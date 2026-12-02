@extends('layout', ['staff' => true])
@section('title', 'Ringkasan antrean per jam')
@section('content')
    @php
        $todayWita = now()->timezone(\App\Services\HourlySummaryService::TIMEZONE)->format('Y-m-d');
        $hasCustomFilters = $summary['date'] !== $todayWita
            || $summary['queue_type'] !== null
            || $summary['include_empty_hours'];
        $peakHour = $summary['peak_hour'];
        $tiedHours = $peakHour['tied_hours'] ?? [];
        $totals = $summary['totals'];
    @endphp

    <div class="page-heading summary-heading">
        <div>
            <h1>Ringkasan antrean per jam</h1>
            <p class="muted">{{ $summary['queue_label'] }} · {{ $summary['active_hours_count'] }} jam aktif ({{ $summary['timezone'] }})</p>
        </div>
        <div class="date-chip"><img src="{{ asset('design/calendar.svg') }}" alt="">{{ $summary['date_label'] }} · {{ $summary['timezone'] }}</div>
    </div>

    <form method="get" action="{{ route('staff.summary') }}" class="filters summary-filters" aria-label="Filter ringkasan per jam">
        <div class="filter-date">
            <label for="summary-date">Tanggal (WITA)</label>
            <input id="summary-date" name="tanggal" type="date" value="{{ old('tanggal', $summary['date']) }}">
        </div>
        <div class="filter-service">
            <label for="summary-service">Jenis layanan</label>
            <select id="summary-service" name="queue_type">
                <option value="">Semua layanan</option>
                @foreach($queueTypes as $type)
                    <option value="{{ $type->value }}" @selected($summary['queue_type'] === $type->value)>{{ $type->label() }}</option>
                @endforeach
            </select>
        </div>
        <label class="filter-checkbox" for="summary-all-hours">
            <input id="summary-all-hours" name="semua_jam" type="checkbox" value="1" @checked($summary['include_empty_hours'])>
            <span>Tampilkan semua 24 jam</span>
        </label>
        <div class="summary-filter-actions">
            <button class="button secondary" type="submit">Terapkan</button>
            @if($hasCustomFilters)
                <a class="filter-reset" href="{{ route('staff.summary') }}">Reset</a>
            @endif
        </div>
    </form>

    <div class="metrics summary-metrics" aria-label="Ringkasan harian">
        <section class="metric metric-waiting">
            <h2>Total antrean</h2>
            <strong>{{ $totals['total'] }}</strong>
            <small>{{ $totals['people'] }} orang · {{ $summary['active_hours_count'] }} jam aktif</small>
        </section>

        <section class="metric metric-called">
            <h2>Jam tersibuk</h2>
            @if($peakHour)
                <strong class="summary-metric-value">{{ $peakHour['label'] }}</strong>
                @if(count($tiedHours) > 1)
                    <small>{{ $peakHour['total'] }} antrean (seri: {{ implode(', ', $tiedHours) }})</small>
                @else
                    <small>{{ $peakHour['total'] }} antrean pada jam puncak</small>
                @endif
            @else
                <strong class="summary-metric-value">—</strong>
                <small>Belum ada antrean</small>
            @endif
        </section>

        <section class="metric metric-arrived">
            <h2>Rincian layanan</h2>
            <strong class="summary-metric-value">Makan di Tempat: {{ $totals['dine_in'] }} · Bawa Pulang: {{ $totals['takeaway'] }}</strong>
            <small>Filter: {{ $summary['queue_label'] }}</small>
        </section>

        <section class="metric metric-summary-status">
            <h2>Status</h2>
            <strong class="summary-metric-value">{{ $totals['completed'] }} selesai</strong>
            <small>Selesai: {{ $totals['completed'] }} · Aktif: {{ $totals['active'] }} · Dilewati: {{ $totals['skipped'] }} · Dibatalkan: {{ $totals['cancelled'] }}</small>
        </section>
    </div>

    <section class="summary-section" aria-labelledby="hourly-breakdown-title">
        <div class="section-heading">
            <h2 id="hourly-breakdown-title">Distribusi antrean per jam</h2>
            <span class="count-chip">{{ count($summary['hours']) }} jam ditampilkan · {{ $summary['timezone'] }}</span>
        </div>

        @if(empty($summary['hours']))
            <div class="empty-state summary-empty">
                <strong>Belum ada antrean pada {{ $summary['date_label'] }}</strong>
                <p>Belum ada tiket yang terdaftar untuk {{ strtolower($summary['queue_label']) }} pada tanggal ini.</p>
                <div class="summary-empty-actions">
                    <a class="button secondary" href="{{ route('staff.summary', array_filter(['tanggal' => $summary['date'], 'queue_type' => $summary['queue_type'], 'semua_jam' => 1])) }}">Tampilkan semua 24 jam</a>
                    @if($summary['date'] !== $todayWita || $summary['queue_type'] !== null)
                        <a class="filter-reset" href="{{ route('staff.summary') }}">Lihat hari ini</a>
                    @endif
                </div>
            </div>
        @else
            <div class="table-scroll summary-table-scroll" tabindex="0" role="region" aria-label="Tabel ringkasan jumlah antrean per jam">
                <table class="summary-table">
                    <caption class="sr-only">Ringkasan jumlah antrean per jam pada {{ $summary['date_label'] }} ({{ $summary['queue_label'] }}) dalam WITA.</caption>
                    <thead>
                        <tr>
                            <th scope="col">Jam (WITA)</th>
                            <th scope="col">Total antrean</th>
                            <th scope="col">Makan di Tempat</th>
                            <th scope="col">Bawa Pulang</th>
                            <th scope="col">Orang</th>
                            <th scope="col">Selesai</th>
                            <th scope="col">Dilewati</th>
                            <th scope="col">Dibatalkan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($summary['hours'] as $row)
                            @php
                                $isPeak = $peakHour !== null && in_array($row['label'], $tiedHours, true);
                            @endphp
                            <tr class="{{ $isPeak ? 'is-peak' : '' }}{{ $row['total'] === 0 ? ' is-empty-hour' : '' }}">
                                <td data-label="Jam (WITA)" class="summary-hour-cell">
                                    <div class="summary-hour-inner">
                                        <strong>{{ $row['label'] }}</strong>
                                        @if($isPeak)
                                            <span class="summary-peak-badge">Puncak</span>
                                        @endif
                                    </div>
                                </td>
                                <td data-label="Total antrean" class="summary-total-cell">
                                    <div class="summary-bar-row">
                                        <strong class="summary-total-value">{{ $row['total'] }}</strong>
                                        <span class="summary-bar-track" aria-hidden="true">
                                            <span class="summary-bar-fill" style="width: {{ $row['bar_percent'] }}%"></span>
                                        </span>
                                    </div>
                                </td>
                                <td data-label="Makan di Tempat" class="summary-num">{{ $row['dine_in'] }}</td>
                                <td data-label="Bawa Pulang" class="summary-num">{{ $row['takeaway'] }}</td>
                                <td data-label="Orang" class="summary-num">{{ $row['people'] }}</td>
                                <td data-label="Selesai" class="summary-num">{{ $row['completed'] }}</td>
                                <td data-label="Dilewati" class="summary-num">{{ $row['skipped'] }}</td>
                                <td data-label="Dibatalkan" class="summary-num">{{ $row['cancelled'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="fine-print">Ringkasan menampilkan jumlah agregat menurut waktu pendaftaran ({{ $summary['timezone'] }}) tanpa data pribadi pelanggan.</p>
    </section>
@endsection
