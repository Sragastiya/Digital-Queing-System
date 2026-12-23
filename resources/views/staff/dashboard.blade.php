@extends('layout', ['staff' => true])
@section('title', 'Kelola antrean')
@section('content')
    @php
        $initialTab = 'queue';
        if ($errors->hasAny(['registration_opens_at', 'restaurant_closes_at', 'registration_cutoff_minutes'])) {
            $initialTab = 'hours';
        } elseif ($errors->hasAny(['active_ticket_quota', 'max_eta_minutes', 'takeaway_processing_capacity'])) {
            $initialTab = 'quota';
        } elseif ($errors->hasAny(['dine_in_seed_minutes', 'takeaway_seed_minutes'])) {
            $initialTab = 'estimate';
        } elseif ($errors->has('enabled')) {
            $initialTab = 'autocall';
        }
    @endphp
    @if($createdLink = session('created_ticket_link'))
        <section class="ticket-link-banner" aria-label="Tautan tiket pelanggan">
            <div class="ticket-link-copy">
                <strong>Tautan tiket pribadi · {{ $createdLink['number'] }} ({{ $createdLink['service'] }})</strong>
                <p class="muted">Tautan ini hanya tampil sekali. Salin dan berikan kepada pelanggan untuk memantau giliran.</p>
            </div>
            <div class="ticket-link-controls">
                <input type="text" readonly value="{{ $createdLink['url'] }}" aria-label="Tautan tiket {{ $createdLink['number'] }}" data-copy-input>
                <button type="button" class="button secondary" data-copy-link="{{ $createdLink['url'] }}" hidden>Salin tautan</button>
            </div>
            <p class="copy-status" data-copy-status role="status" aria-live="polite"></p>
        </section>
    @endif
    <section class="staff-cancellations" aria-label="Pembatalan setelah dipanggil">
        <div data-staff-cancellations data-latest-id="{{ $calledCancellations->first()?->id }}" aria-live="polite">
            @include('staff.partials.cancellation-notices')
        </div>
    </section>
    <div class="staff-tabs" data-staff-tabs data-initial-tab="{{ $initialTab }}">
        <section class="tab-panel" id="panel-queue" role="tabpanel" aria-labelledby="tab-queue" data-tab-panel="queue" @if($initialTab !== 'queue') hidden @endif>
            <div class="page-heading">
                <div>
                    <span class="panel-eyebrow">Hari ini</span>
                    <h1>Kelola antrean</h1>
                </div>
                <div class="date-chip"><img src="{{ asset('design/calendar.svg') }}" alt="">{{ now()->timezone('Asia/Makassar')->locale('id')->translatedFormat('l, j F Y') }}</div>
            </div>
            <div class="refresh-row">
                <p class="refresh-state" id="refresh-state" role="status" aria-live="polite">● Diperbarui otomatis</p>
                <button type="button" class="refresh-button" data-refresh>Perbarui</button>
            </div>
            <div id="staff-board" data-queue-type="{{ $queueType->value }}" data-staff-poll="{{ route('staff.poll', array_merge(request()->only('q', 'status', 'page'), ['queue_type' => $queueType->value])) }}">
                @include('staff.partials.board')
            </div>
            <noscript><p class="notice">Muat ulang halaman untuk melihat status antrean terbaru.</p></noscript>
        </section>

        <section class="tab-panel" id="panel-hours" role="tabpanel" aria-labelledby="tab-hours" data-tab-panel="hours" @if($initialTab !== 'hours') hidden @endif>
            <div class="page-heading">
                <div>
                    <span class="panel-eyebrow">Pengaturan</span>
                    <h1>Jam pendaftaran</h1>
                </div>
            </div>
            @if($settings->operationsAvailable())
                <details class="settings-panel" @if($errors->hasAny(['registration_opens_at', 'restaurant_closes_at', 'registration_cutoff_minutes'])) open @endif>
                    <summary>Jam pendaftaran restoran</summary>
                    <p class="muted" id="registration-hours-help">Gunakan waktu WITA. Pendaftaran kedua layanan berhenti 30–60 menit sebelum restoran tutup. Tiket yang sudah ada tetap dilayani. Kosongkan semua isian untuk menonaktifkan jadwal harian.</p>
                    <form method="post" action="{{ route('staff.operations.hours') }}">
                        @csrf
                        <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                        <label for="registration_opens_at">Jam buka pendaftaran</label>
                        <input type="time" id="registration_opens_at" name="registration_opens_at" value="{{ old('registration_opens_at', substr((string) $settings->registration_opens_at, 0, 5)) }}" aria-describedby="registration-hours-help{{ $errors->has('registration_opens_at') ? ' registration-opens-error' : '' }}" @error('registration_opens_at') aria-invalid="true" @enderror>
                        @error('registration_opens_at')<p class="field-error" id="registration-opens-error">{{ $message }}</p>@enderror
                        <label for="restaurant_closes_at">Jam tutup restoran</label>
                        <input type="time" id="restaurant_closes_at" name="restaurant_closes_at" value="{{ old('restaurant_closes_at', substr((string) $settings->restaurant_closes_at, 0, 5)) }}" aria-describedby="registration-hours-help{{ $errors->has('restaurant_closes_at') ? ' restaurant-closes-error' : '' }}" @error('restaurant_closes_at') aria-invalid="true" @enderror>
                        @error('restaurant_closes_at')<p class="field-error" id="restaurant-closes-error">{{ $message }}</p>@enderror
                        <label for="registration_cutoff_minutes">Hentikan pendaftaran berapa menit sebelum tutup?</label>
                        <input type="number" id="registration_cutoff_minutes" name="registration_cutoff_minutes" min="30" max="60" value="{{ old('registration_cutoff_minutes', $settings->registration_cutoff_minutes) }}" aria-describedby="registration-hours-help{{ $errors->has('registration_cutoff_minutes') ? ' registration-cutoff-error' : '' }}" @error('registration_cutoff_minutes') aria-invalid="true" @enderror>
                        @error('registration_cutoff_minutes')<p class="field-error" id="registration-cutoff-error">{{ $message }}</p>@enderror
                        <button class="button" data-loading-label="Menyimpan…">Simpan jam pendaftaran</button>
                    </form>
                </details>
            @else
                <p class="empty-state">Belum tersedia untuk layanan ini.</p>
            @endif
        </section>

        <section class="tab-panel" id="panel-quota" role="tabpanel" aria-labelledby="tab-quota" data-tab-panel="quota" @if($initialTab !== 'quota') hidden @endif>
            <div class="page-heading">
                <div>
                    <span class="panel-eyebrow">Pengaturan</span>
                    <h1>Kuota &amp; kapasitas</h1>
                </div>
            </div>
            @if($settings->activeTicketQuotaAvailable($queueType))
                <details class="settings-panel" @if($errors->hasAny(['active_ticket_quota', 'max_eta_minutes'])) open @endif>
                    <summary>Kuota pendaftaran · {{ $queueType->label() }}</summary>
                    <p class="muted" id="quota-help">Kuota menghitung tiket Menunggu, Dipanggil, dan Hadir. Antrean menerima pendaftaran kembali saat jumlah tiket aktif turun di bawah kuota. Kosongkan untuk melepas batas.</p>
                    <form method="post" action="{{ route('staff.settings.quota') }}">
                        @csrf
                        <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                        <label for="active_ticket_quota">Maksimum tiket aktif (opsional)</label>
                        <input id="active_ticket_quota" name="active_ticket_quota" type="number" min="1" max="2147483647" value="{{ old('active_ticket_quota', $settings->activeTicketQuota($queueType)) }}" aria-describedby="quota-help{{ $errors->has('active_ticket_quota') ? ' quota-error' : '' }}" @error('active_ticket_quota') aria-invalid="true" @enderror>
                        @error('active_ticket_quota')<p class="field-error" id="quota-error">{{ $message }}</p>@enderror
                        @if($settings->operationsAvailable())
                            <label for="max_eta_minutes">Maksimum perkiraan tunggu (menit, opsional)</label>
                            <p class="muted" id="eta-limit-help">Pendaftaran berhenti saat perkiraan tunggu pelanggan berikutnya melebihi batas ini. Saat perkiraan belum tersedia, kuota tiket aktif tetap berlaku.</p>
                            <input id="max_eta_minutes" name="max_eta_minutes" type="number" min="1" max="1440" value="{{ old('max_eta_minutes', $settings->etaLimitMinutesFor($queueType)) }}" aria-describedby="eta-limit-help{{ $errors->has('max_eta_minutes') ? ' eta-limit-error' : '' }}" @error('max_eta_minutes') aria-invalid="true" @enderror>
                            @error('max_eta_minutes')<p class="field-error" id="eta-limit-error">{{ $message }}</p>@enderror
                        @endif
                        <button class="button" data-loading-label="Menyimpan…">Simpan kuota</button>
                    </form>
                </details>
            @endif
            @if($queueType === \App\Enums\QueueType::Takeaway && ($takeawayCapacity['available'] ?? false))
                <details class="settings-panel" @if($errors->has('takeaway_processing_capacity')) open @endif>
                    <summary>Kapasitas layanan · Bawa Pulang</summary>
                    <p class="muted" id="takeaway-capacity-help">Mengatur batas maksimum tiket Bawa Pulang yang dapat berstatus Dipanggil atau Hadir secara bersamaan agar sesuai dengan kapasitas dapur atau kasir. Setiap panggilan memakai 1 slot kapasitas, dan slot kembali kosong saat tiket diselesaikan, dilewati, atau dibatalkan. Kosongkan isian untuk menonaktifkan batas (contoh opsional: 3).</p>
                    <form method="post" action="{{ route('staff.settings.capacity') }}">
                        @csrf
                        <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                        <label for="takeaway_processing_capacity">Maksimum pesanan diproses bersamaan (opsional)</label>
                        <input id="takeaway_processing_capacity" name="takeaway_processing_capacity" type="number" min="1" max="2147483647" value="{{ old('takeaway_processing_capacity', $takeawayCapacity['limit']) }}" aria-describedby="takeaway-capacity-help{{ $errors->has('takeaway_processing_capacity') ? ' takeaway-capacity-error' : '' }}" @error('takeaway_processing_capacity') aria-invalid="true" @enderror>
                        @error('takeaway_processing_capacity')<p class="field-error" id="takeaway-capacity-error">{{ $message }}</p>@enderror
                        <button class="button" data-loading-label="Menyimpan…">Simpan kapasitas</button>
                    </form>
                </details>
            @endif
            @unless($settings->activeTicketQuotaAvailable($queueType) || ($queueType === \App\Enums\QueueType::Takeaway && ($takeawayCapacity['available'] ?? false)))
                <p class="empty-state">Belum tersedia untuk layanan ini.</p>
            @endunless
        </section>

        <section class="tab-panel" id="panel-estimate" role="tabpanel" aria-labelledby="tab-estimate" data-tab-panel="estimate" @if($initialTab !== 'estimate') hidden @endif>
            <div class="page-heading">
                <div>
                    <span class="panel-eyebrow">Pengaturan</span>
                    <h1>Perkiraan tunggu</h1>
                </div>
            </div>
            @if($settings->seedAvailable(\App\Enums\QueueType::DineIn) && $settings->seedAvailable(\App\Enums\QueueType::Takeaway))
                <details class="settings-panel" @if($errors->has('dine_in_seed_minutes') || $errors->has('takeaway_seed_minutes')) open @endif>
                    <summary>Pengaturan perkiraan tunggu</summary>
                    <p class="muted" id="estimate-help">Nilai awal dipakai saat kurang dari 3 tiket selesai dalam 60 menit terakhir. Setelah cukup, perkiraan menyesuaikan otomatis (Makan di Tempat menurut jumlah orang di depan; Bawa Pulang menurut jumlah antrean di depan). Kosongkan nilai awal agar perkiraan belum ditampilkan sebelum data cukup.</p>
                    <form method="post" action="{{ route('staff.settings') }}">
                        @csrf
                        <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                        <label for="dine_in_seed_minutes">Nilai awal Makan di Tempat (menit/orang, opsional)</label>
                        <input id="dine_in_seed_minutes" name="dine_in_seed_minutes" type="number" step="0.5" min="0.5" max="1440" value="{{ old('dine_in_seed_minutes', $settings->dine_in_seed_minutes) }}" aria-describedby="estimate-help{{ $errors->has('dine_in_seed_minutes') ? ' dine-in-seed-error' : '' }}" @error('dine_in_seed_minutes') aria-invalid="true" @enderror>
                        @error('dine_in_seed_minutes')<p class="field-error" id="dine-in-seed-error">{{ $message }}</p>@enderror
                        <label for="takeaway_seed_minutes">Nilai awal Bawa Pulang (menit/tiket, opsional)</label>
                        <input id="takeaway_seed_minutes" name="takeaway_seed_minutes" type="number" step="0.5" min="0.5" max="1440" value="{{ old('takeaway_seed_minutes', $settings->takeaway_seed_minutes) }}" aria-describedby="estimate-help{{ $errors->has('takeaway_seed_minutes') ? ' takeaway-seed-error' : '' }}" @error('takeaway_seed_minutes') aria-invalid="true" @enderror>
                        @error('takeaway_seed_minutes')<p class="field-error" id="takeaway-seed-error">{{ $message }}</p>@enderror
                        <button class="button" data-loading-label="Menyimpan…">Simpan perkiraan</button>
                    </form>
                </details>
            @else
                <p class="empty-state">Belum tersedia untuk layanan ini.</p>
            @endif
        </section>

        <section class="tab-panel" id="panel-autocall" role="tabpanel" aria-labelledby="tab-autocall" data-tab-panel="autocall" @if($initialTab !== 'autocall') hidden @endif>
            <div class="page-heading">
                <div>
                    <span class="panel-eyebrow">Pengaturan</span>
                    <h1>Panggilan otomatis</h1>
                </div>
            </div>
            @if($settings->autoCallAvailable($queueType))
                <details class="settings-panel" @if($errors->has('enabled')) open @endif>
                    <summary>Panggilan otomatis · {{ $queueType->label() }}</summary>
                    <p class="muted" id="auto-call-help">Saat pelanggan yang sudah dipanggil membatalkan sendiri, sistem akan memanggil satu pelanggan berikutnya jika ada yang menunggu di layanan ini.</p>
                    <form method="post" action="{{ route('staff.settings.auto-call') }}">
                        @csrf
                        <input type="hidden" name="queue_type" value="{{ $queueType->value }}">
                        <label for="auto-call-enabled">Panggilan setelah pembatalan</label>
                        <select id="auto-call-enabled" name="enabled" aria-describedby="auto-call-help{{ $errors->has('enabled') ? ' auto-call-error' : '' }}" @error('enabled') aria-invalid="true" @enderror>
                            <option value="0" @selected(!old('enabled', $settings->autoCallEnabled($queueType)))>Nonaktif</option>
                            <option value="1" @selected(old('enabled', $settings->autoCallEnabled($queueType)))>Aktif</option>
                        </select>
                        @error('enabled')<p class="field-error" id="auto-call-error">{{ $message }}</p>@enderror
                        <button class="button" data-loading-label="Menyimpan…">Simpan panggilan otomatis</button>
                    </form>
                </details>
            @else
                <p class="empty-state">Belum tersedia untuk layanan ini.</p>
            @endif
        </section>
    </div>
@endsection
