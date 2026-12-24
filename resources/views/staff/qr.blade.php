@extends('layout', ['staff' => true])
@section('title', 'Kode QR pendaftaran')
@section('content')
    <div class="page-heading qr-screen-only">
        <div>
            <span class="panel-eyebrow">Akses pelanggan</span>
            <h1>Kode QR pendaftaran</h1>
            <p class="muted">Cetak atau unduh kode QR agar pelanggan dapat mengambil nomor antrean langsung dari ponsel tanpa aplikasi tambahan.</p>
        </div>
    </div>

    @if($urlError)
        <div class="errors qr-screen-only" role="alert" tabindex="-1" data-error-summary>
            <strong>Alamat pendaftaran belum valid.</strong>
            <ul>
                <li>{{ $urlError }}</li>
            </ul>
        </div>
    @endif

    @if($isLocalhost)
        <div class="qr-localhost-tip qr-screen-only" role="note">
            <strong>Alamat saat ini mengarah ke perangkat lokal ({{ $displayUrl }})</strong>
            <p>Ponsel pelanggan tidak dapat membuka <code>localhost</code> atau <code>127.0.0.1</code>. Untuk pemindaian lewat Wi-Fi lokal atau demo langsung, jalankan server di jaringan LAN (misalnya <code>php artisan serve --host=0.0.0.0 --port=8085</code>), lalu masukkan alamat IP LAN atau domain publik di bawah.</p>
        </div>
    @endif

    <div class="qr-workspace">
        <section class="qr-controls-card qr-screen-only" aria-labelledby="qr-controls-heading">
            <h2 id="qr-controls-heading">Pengaturan alamat QR</h2>
            <p class="muted">Kode QR otomatis menggunakan alamat halaman utama pendaftaran saat ini dan tidak pernah memuat tautan tiket pribadi pelanggan.</p>

            <form method="get" action="{{ route('staff.qr') }}" class="qr-url-form">
                <label for="qr-url">Alamat halaman pendaftaran</label>
                <input id="qr-url"
                       name="url"
                       type="url"
                       value="{{ $inputUrl }}"
                       placeholder="http://192.168.1.10:8085/"
                       inputmode="url"
                       autocomplete="off"
                       aria-describedby="{{ $urlError ? 'qr-url-error qr-url-help' : 'qr-url-help' }}"
                       @if($urlError) aria-invalid="true" @endif>
                @if($urlError)
                    <p id="qr-url-error" class="field-error">{{ $urlError }}</p>
                @endif
                <small id="qr-url-help" class="field-help">Hanya alamat dasar (<code>http://</code> atau <code>https://</code> tanpa subpath atau parameter query) yang diterima.</small>

                <div class="qr-form-actions">
                    <button type="submit" class="button secondary">Perbarui QR</button>
                    @if($isCustomUrl || $urlError)
                        <a class="filter-reset" href="{{ route('staff.qr') }}">Gunakan alamat saat ini</a>
                    @endif
                </div>
            </form>

            <div class="qr-action-group qr-copy-box">
                <h3>Cetak &amp; bagikan</h3>
                <div class="qr-action-buttons">
                    <button type="button" class="button" data-print-page hidden>Cetak poster QR</button>
                    <a class="button secondary" href="{{ route('staff.qr.download', $isCustomUrl ? ['url' => $targetUrl] : []) }}">Unduh SVG</a>
                    <button type="button"
                            class="button secondary"
                            data-copy-link="{{ $targetUrl }}"
                            data-copy-status-text="Tautan pendaftaran berhasil disalin."
                            data-copy-error-text="Tidak dapat menyalin otomatis. Salin tautan dari kolom alamat di atas atau bagian bawah poster."
                            hidden>Salin tautan</button>
                </div>
                <p class="copy-status" role="status" aria-live="polite" data-copy-status></p>
                <noscript>
                    <p class="fine-print">Gunakan menu cetak browser (Ctrl+P / Cmd+P) untuk mencetak poster di halaman ini, atau klik <strong>Unduh SVG</strong>.</p>
                </noscript>
                <p class="fine-print">Saat mencetak, navigasi staf dan formulir ini disembunyikan otomatis sehingga hanya poster QR yang tercetak pada satu halaman.</p>
            </div>
        </section>

        <section class="qr-poster-wrap" aria-label="Pratinjau poster QR yang dapat dicetak">
            <article class="qr-poster">
                <header class="qr-poster-head">
                    <span class="qr-poster-eyebrow">ANTREAN DIGITAL</span>
                    <h2>Nasi Pedas Bu Andika</h2>
                    <p>Cabang Utama · Kuta</p>
                </header>

                <div class="qr-poster-body">
                    <p class="qr-poster-cta">Scan QR untuk Ambil Nomor Antrean</p>
                    <p class="qr-poster-sub">Scan with your phone camera to join the queue (ID / EN)</p>

                    <div class="qr-frame">
                        {!! $qrSvg !!}
                    </div>

                    <div class="qr-service-pills" aria-label="Layanan yang tersedia">
                        <span class="qr-pill qr-pill-dinein">Makan di Tempat (M)</span>
                        <span class="qr-pill qr-pill-takeaway">Bawa Pulang (B)</span>
                    </div>

                    <ol class="qr-steps">
                        <li>Arahkan kamera ponsel ke kode QR di atas.</li>
                        <li>Pilih layanan, lalu isi nama dan jumlah orang.</li>
                        <li>Simpan halaman tiket untuk memantau giliran Anda.</li>
                    </ol>
                </div>

                <footer class="qr-poster-foot">
                    <span>Atau buka alamat berikut di browser ponsel:</span>
                    <strong>{{ $displayUrl }}</strong>
                </footer>
            </article>
        </section>
    </div>
@endsection
