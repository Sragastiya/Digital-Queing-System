# Verifikasi dan pekerjaan lanjutan

## Finalisasi pra-demo: lokalisasi error, salin tautan, perbaikan polling, uji MariaDB, browser, dan seeder demo — 24 Desember 2026

- **Perubahan aplikasi dan pengujian:**
  - Lokalisasi penuh pesan validasi `QueueService` dan `QueueOperationMode` ke `lang/{id,en}/queue.php` untuk alur pelanggan dwibahasa (`F9`) serta pembersihan konstanta mati `QueueAdmissionService::DESCRIPTION`.
  - Tombol salin tautan tiket pada halaman tiket aktif (`resources/views/customer/ticket.blade.php`, `public/app.js` dengan fallback `execCommand` untuk demo HTTP LAN dan pemulihan fokus) serta banner tautan tiket privat satu kali tampil setelah penambahan manual staf (`/staf/tambah` → `StaffQueueController`, `resources/views/staff/dashboard.blade.php`, header `Cache-Control: no-store, private` dan `Referrer-Policy: no-referrer`, tanpa menyimpan token mentah di database atau mengeksposnya di `/staf/status`).
  - Perbaikan bug redirect validasi yang ditemukan saat uji browser langsung: permintaan polling (`/antrean/status`, `/tiket/{token}/status`, `/staf/status`) kini mengirim dan menandai header `X-Requested-With: XMLHttpRequest` agar `StartSession::storeCurrentUrl()` tidak menimpa `_previous.url` ketika halaman memakai `no-referrer`.
  - Perbaikan assertion FIFO pada skenario kapasitas Bawa Pulang di `tests/Support/concurrency.php` agar memeriksa dua tiket `Waiting` terdepan sesuai `waitingInCallOrder()`.
  - Penambahan perintah data demo sintetis `php artisan pbl:demo-seed [--fresh] [--save-links]` (`app/Services/DemoQueueSeederService.php`, `routes/console.php`) yang ditolak pada lingkungan `production`, mempertahankan akun staf (`users`), mengaktifkan EWMA dinamis dan ringkasan per jam hari ini, serta tidak mencetak token ke stdout.
- **PHPUnit SQLite `:memory:` (`DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= php artisan test --compact`):** **117 pengujian, 1.708 assertion** lulus (`7,40 s`).
- **PHPUnit MariaDB `13.1.2-MariaDB-ubu2604` (`pbl_testing`):** **117 pengujian, 1.708 assertion** lulus (`29,82 s`), memverifikasi seluruh 10 migration domain termasuk tiga migration `2026_11_30_*` (`F2`, `F6`, `F10`/`F13`), `F9`, `F11`, salin tautan, perbaikan polling, dan `pbl:demo-seed`.
- **Concurrency MariaDB (`php tests/Support/concurrency.php` pada `pbl_concurrency`):** seluruh **7 skenario balapan** lulus (`28 s`), termasuk skenario slot kapasitas pemrosesan terakhir Bawa Pulang dan penutupan restoran serentak dengan pendaftaran.
- **Pemeriksaan browser langsung (desktop `1280×800` dan mobile `390×844`):** dijalankan terhadap server Laravel sementara dengan database SQLite sekali pakai dan data sintetis (tanpa menyentuh data operasional). Seluruh alur terverifikasi tanpa overflow horizontal, tanpa ikon rusak, dan tanpa error konsol: pendaftaran pelanggan (`ID`/`EN`, EWMA aktif), halaman tiket pelanggan `EN` `390px` (salin tautan, dialog pilihan F12, error `Give turn` berbahasa Inggris pasca-polling), login staf terpusat, dasbor staf (sidebar dapat dilipat, 4 tab pengaturan, dialog konfirmasi keluar, indikator kapasitas Bawa Pulang, tambah manual 12 orang + banner tautan privat satu kali + salin tautan), serta halaman `Ringkasan per jam` (`/staf/ringkasan`, F11).
- **Lint & kebersihan diff:** `node --check public/app.js`, `php -l` pada seluruh berkas PHP yang diubah/ditambah, dan `git diff --check` lulus bersih.
- **Batas verifikasi yang tersisa:** validasi parameter operasional bersama pihak restoran (Nasi Pedas Bu Andika), uji black-box formal dan evaluasi kegunaan (SUS) dengan partisipan nyata, sinkronisasi ulang dokumen proposal/diagram formal, serta pembaruan kanvas Figma V2 masih berada di luar cakupan verifikasi kode ini.

## Verifikasi UI/UX staf dan pemeriksaan lintas platform (`4029290`) — 21 Desember 2026

- **PHPUnit (`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact`):** **110 pengujian, 1.626 assertion** lulus (`3,58 s`) pada commit `4029290` (sidebar staf dapat dilipat, tab pengaturan staf, dialog konfirmasi keluar, halaman login staf terpusat, serta seluruh regresi F1–F13).
- **JavaScript & PHP lint:** `node --check public/app.js` lulus (memverifikasi seluruh perubahan JavaScript hingga F10/F13 dan `4029290`); `php -l` pada seluruh berkas PHP di `app/`, `routes/`, `lang/`, dan `database/migrations/` lulus tanpa galat sintaks; `git diff --check` bersih.
- **Batas verifikasi:** `.env.testing` menunjuk `127.0.0.1:3311` (`pbl_testing`), dan layanan MySQL/MariaDB lokal tidak aktif pada sesi pengujian ini (port `3306`/`3311` tertutup), sehingga suite MySQL (`pbl_testing`), `tests/Support/concurrency.php` (`pbl_concurrency`), penerapan tiga migration `2026_11_30_*` pada database demo MySQL, serta pemeriksaan visual browser langsung (`390px`/desktop) masih menunggu.

## Ringkasan jumlah antrean per jam (F11 backend & UI) — 2 Desember 2026

- **PHPUnit (`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact`):** **110 pengujian, 1.626 assertion** lulus. Kasus di `HourlySummaryTest` mencakup proteksi autentikasi staf (redirect HTML & 401 JSON), validasi filter `tanggal`/`queue_type`/`semua_jam`, pengelompokan jam WITA lintas batas tengah malam UTC (`23:30 WITA` vs `00:15 WITA`), rincian layanan dan status, deteksi jam tersibuk termasuk kondisi seri (`tied_hours`), tampilan default jam aktif saja vs `semua_jam=1` (24 jam), hari kosong, header `Cache-Control: no-store, private`, tidak adanya PII pelanggan pada HTML maupun JSON, serta assertion antarmuka untuk navigasi sidebar (`Kelola antrean` vs `Ringkasan per jam` beserta `nav-active`/`aria-current="page"`), form filter + tautan `Reset`, 4 kartu metrik, tampilan jam puncak & seri, baris tabel + batang CSS murni, dan kondisi kosong.
- `php -l` pada seluruh berkas PHP yang ditambah/diubah dan `git diff --check` lulus. `public/app.js` tidak diubah.
- **Batas verifikasi:** MySQL lokal tidak aktif sehingga `pbl_testing` belum dijalankan ulang untuk F11. Pembuatan frame terpisah F11 pada halaman Figma V2 dan inspeksi visual browser terintegrasi terhenti oleh `chrome_devtools` MCP (`Could not find DevToolsActivePort for chrome at C:\Users\sraga\AppData\Local\Google\Chrome\User Data\DevToolsActivePort (ENOENT)`), sehingga frame Figma V2 F11 dan verifikasi visual langsung `390px`/desktop di browser masih perlu dijalankan setelah Chrome remote debugging aktif.

## Alasan jeda/penutupan dan perkiraan buka kembali (F10 & F13) — 30 November 2026

- **PHPUnit (`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact`):** **106 pengujian, 1.492 assertion** lulus (termasuk uji UI F6 yang ada serta suite baru `F10AndF13ReasonsReopenTest`). Cakupan baru memeriksa validasi alasan wajib sesuai mode, penolakan alasan salah mode atau catatan >160 karakter, escaping HTML pada catatan tambahan, tampilan dwibahasa ID/EN pada `/` dan `/tiket/{token}` beserta JSON polling, pembersihan alasan saat dibuka kembali, perkiraan buka kembali saat kuota penuh (Makan di Tempat dan Bawa Pulang), batas ETA, kondisi laju belum tersedia, deteksi `past_cutoff`, serta migration up/down terisolasi untuk `2026_11_30_000003_add_operation_reasons`.
- `php -l` pada seluruh berkas PHP yang diubah/ditambah dan `git diff --check` lulus.
- **Batas verifikasi:** `node` tidak tersedia pada `PATH` sesi ini sehingga `node --check public/app.js` tidak dijalankan; MySQL lokal tidak aktif sehingga `pbl_testing`, `tests/Support/concurrency.php` (`pbl_concurrency`), serta uji visual browser desktop/mobile belum dijalankan.

## Kapasitas pemrosesan Bawa Pulang (F6 backend) — 30 November 2026

- **PHPUnit (`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact`):** **102 pengujian, 1.359 assertion** lulus. Kasus baru di `TakeawayCapacityTest` menguji hak akses & validasi `POST /staf/pengaturan/kapasitas`, default kosong (`null`), perhitungan slot `Called + Arrived`, penolakan panggilan Bawa Pulang saat penuh tanpa mencatat event, replay panggilan sah, isolasi Makan di Tempat, pembebasan slot pada `complete`/`skip`/`cancel`, penahanan & pengaktifan panggilan otomatis D05 sesuai kapasitas, payload view/`/staf/status`, serta migration up/down terisolasi untuk `2026_11_30_000002_add_takeaway_processing_capacity`.
- `php -l` pada seluruh berkas PHP yang diubah/ditambah dan `git diff --check` lulus. Pada commit backend `c4ea723`, belum ada perubahan pada view Blade, CSS, atau JavaScript (antarmuka dasbor F6 kemudian ditambahkan pada commit `ddaad59` dan diverifikasi melalui assertion antarmuka di `TakeawayCapacityTest` pada rangkaian pengujian 30 Nov, 2 Des, dan 21 Des).
- **Batas verifikasi:** skrip `tests/Support/concurrency.php` diperbarui dengan skenario balapan panggilan serentak pada slot kapasitas terakhir, tetapi MySQL lokal tidak aktif sehingga suite MySQL (`pbl_testing` dan `pbl_concurrency`) serta penerapan migration pada database demo lokal belum dijalankan.

## Batas jumlah orang dan penomoran M/B per layanan (F2) — 30 November 2026

- **PHPUnit (`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact`):** **98 pengujian, 1.288 assertion** lulus. Kasus baru di `F2RegistrationNumberingTest` menguji batas `1–10` pelanggan pada kedua layanan (ID dan EN termasuk pesan hubungi staf), pendaftaran manual staf di atas 10 orang hingga batas penyimpanan (`65535`), penomoran independen `M-001`/`B-001`, pencarian staf sadar-prefiks (`M-`, `B-`, `A-`, angka), serta migration up/down terisolasi untuk `2026_11_30_000001_add_service_ticket_numbering`.
- `php -l` pada seluruh berkas PHP yang diubah/ditambah dan `git diff --check` lulus tanpa error. `public/app.js` tidak diubah (`node` tidak tersedia pada `PATH` sesi ini).
- **Batas verifikasi:** MySQL lokal tidak aktif saat pengujian sehingga suite MySQL (`pbl_testing`), skrip `tests/Support/concurrency.php` (`pbl_concurrency`), pemeriksaan browser desktop/mobile, serta penerapan migration pada database demo lokal belum dijalankan.

## Operasional restoran dan jam pendaftaran — 27 November 2026

- **91 pengujian, 1.177 assertion** lulus masing-masing di SQLite :memory: dan MySQL pbl_testing. Pemeriksaan mencakup izin staf, jeda kedua layanan, pembekuan dan pergeseran deadline, penutupan dengan riwayat, buka kembali, jam WITA yang melintasi tengah malam, batas sebelum tutup, serta batas ETA sebelum pembulatan.
- MySQL pbl_concurrency lulus. Penutupan serentak dengan pendaftaran menghasilkan tiket yang ditolak atau dibatalkan dengan riwayat. Tiket Hadir tetap utuh.
- Pada aplikasi sementara, browser menguji panggilan, jeda aktual pada tiket yang sedang dipantau, melanjutkan hitung mundur, dialog tutup, pembatalan dengan alasan restoran ditutup, buka kembali, serta batas jam pada form yang sudah dibuka tanpa menghilangkan isian pelanggan.
- Migration mula-mula diuji pada database terisolasi.
- Setelah pengguna menyetujui aktivasi lokal, kedua migration kuota dan operasional diterapkan pada database SQLite yang digunakan checkout. Backup privat lolos pemeriksaan integritas dan SHA-256 sebelum migration. Perbandingan sebelum/sesudah mengonfirmasi 10 tiket, 35 event, 1 akun staf, dan nilai pengaturan lama tetap identik. Dasbor staf merender tombol Jeda layanan dan mode tetap Berjalan.

## Kuota aktif dan pratinjau panggilan — 27 November 2026

- **86 pengujian, 1.002 assertion** lulus masing-masing di SQLite :memory: dan MySQL pbl_testing. Cakupan baru memeriksa kuota per layanan, pembukaan kembali setelah tiket terminal, pengaturan staf, penambahan manual, penolakan pindah layanan tanpa mengubah tiket asal, retry, kandidat panggilan yang sudah berubah, dan regresi F7.
- MySQL pbl_concurrency membuktikan bahwa dua pendaftaran serentak hanya dapat mengisi satu slot terakhir. Pemeriksaan sebelumnya untuk konflik panggilan, pembatalan, pindah layanan, dan aksi F7 juga lulus.
- Pada aplikasi Laravel dengan database SQLite sementara, pelanggan melihat status Penuh dan tombol nonaktif. Perubahan kuota oleh staf membuka kembali form yang sudah terbuka tanpa menghapus nama yang diisi. Panggilan staf memanggil tiket yang ditampilkan di pratinjau.
- Pemeriksaan sintaks JavaScript dan whitespace lulus. Migration kuota diuji pada database terisolasi. Database operasional tidak diubah.

## Kedatangan terlambat dan tiket dilewati — 27 November 2026

- **81 tests, 903 assertions** lulus pada SQLite `:memory:` dan MySQL `pbl_testing`. Cakupan F7 meliputi batas hadir tiap layanan, aksi pada deadline, hak staf, retry, perpanjangan satu kali, permintaan skip setelah deadline berubah, check-in terlambat, pembatalan dengan alasan, riwayat lama, status akhir pelanggan, serta urutan dan ETA.
- Pemeriksaan MySQL `pbl_concurrency` lulus, termasuk dua aksi serentak skip/perpanjang dan skip/check-in. Masing-masing hanya mencatat satu keputusan yang berlaku pada tiket. Pemeriksaan JavaScript dan whitespace lulus.
- Browser memakai server sementara dengan database SQLite dan pelanggan sintetis. Verifikasi mencakup dialog staf, pembaruan deadline pada halaman tiket yang sudah terbuka, peringatan lima menit, status Dilewati dan tautan nomor baru. Tampilan desktop serta tiket pelanggan pada lebar 390 piksel tidak meluap horizontal.
- F7 memakai kolom dan riwayat yang sudah ada. Database operasional tidak diubah. Versi kode sebelum F7 belum mengenali status `skipped` yang baru, sehingga penurunan versi setelah ada tiket Dilewati perlu menjaga keterbacaan status tersebut.

## Estimasi waktu tunggu dinamis — 25 November 2026

- Perubahan kode meliputi migration `2026_11_25_000001_add_service_estimate_seeds`, helper nilai awal pada `QueueSetting`, perhitungan dinamis dan rentang pada `WaitEstimateService`, pengaturan staf pada `StaffQueueController` / `staff/dashboard.blade.php`, tampilan rentang + jumlah orang di depan pada `join.blade.php` / `ticket.blade.php` / `public/app.js`, serta pembaruan dan penambahan uji fitur (`WaitEstimateTest`).
- **PHPUnit (`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact`):** **75 tests, 811 assertions** lulus pada PHP 8.5.13 (CachyOS). Kasus baru di `WaitEstimateTest` menguji nilai awal per layanan, bobot jumlah orang Makan di Tempat dan per tiket Bawa Pulang, EWMA 0,3/0,7 atas selang antar-panggilan dengan pembagi `party_size` tiket sebelumnya, jendela 60 menit, batas 10 tiket selesai, pengecualian tiket batal/dilewati, validasi pengaturan staf, serta migration up/down terisolasi.
- `node --check public/app.js` dan `git diff --check` lulus.
- **Batas verifikasi:** pemeriksaan MySQL (`pbl_testing` dan `pbl_concurrency`), pemeriksaan browser desktop/mobile, serta aktivasi migration `2026_11_25_000001_add_service_estimate_seeds` pada database lokal operasional belum dijalankan.

## Pemberitahuan pembatalan dan panggilan otomatis — 18 November 2026

- **69 tests, 744 assertions** lulus pada SQLite `:memory:` dan MySQL `pbl_testing`. Kasus baru mencakup pengaturan awal nonaktif, validasi dan autentikasi perubahan pengaturan, notifikasi lintas layanan/filter, pengecualian pembatalan Waiting/staf/transfer, urutan setelah beri giliran, batas hadir baru, serta antrean kosong dan retry. Run SQLite pertama terkena konflik penulisan cache Blade pada Windows saat suite berjalan bersamaan. Run dengan cache Blade tersendiri lulus.
- MySQL concurrency pada `pbl_concurrency` lulus. Dua retry pembatalan Called dan satu panggilan manual serentak menghasilkan tepat satu panggilan otomatis dan satu panggilan manual untuk tiket berbeda dalam layanan yang sama. Layanan lain tidak berubah.
- Browser dengan database SQLite sementara dan data sintetis memverifikasi login staf, pemberitahuan lintas tab, pilihan awal Nonaktif, pengaktifan Bawa Pulang, pemberitahuan polling saat filter sedang diedit, serta pemberitahuan dan tiket pengganti setelah muat ulang. Panel tidak menambah overflow horizontal pada tampilan desktop maupun 390 piksel. Pembatalan browser dipicu melalui QueueService di fixture dan endpoint pelanggan diuji terpisah oleh PHPUnit.
- Pemberitahuan memakai event yang sudah ada. Migration pengaturan baru sudah diuji pada database terisolasi, tetapi masih menunggu aktivasi pada database lokal operasional. Sebelum migration pengaturan diterapkan, pilihan panggilan otomatis tidak tampil dan panggilan otomatis tetap nonaktif.

## Pilihan antrean pelanggan — 18 November 2026

- Cakupan pengguna: S-PROP-REV §6.2.5/F12, dengan jawaban eksplisit Waiting-only untuk pindah/beri giliran dan konfirmasi baru boleh mengulangi beri giliran. Keputusan dicatat pada D04 dan spesifikasi; aturan lain dalam proposal tetap di luar tugas ini.
- Pemeriksaan baru: **64 tests, 681 assertions**, seluruhnya lulus pada SQLite `:memory:` dan MySQL `pbl_testing`. Environment proses memilih koneksi dan mengosongkan DB_URL; guard memeriksa database yang sudah di-resolve sebelum RefreshDatabase. Tidak ada uji yang diarahkan ke `pbl`.
- Kasus baru menguji kedua arah perpindahan, nomor global baru, akhir antrean tujuan, hash/tautan privat, riwayat asal/pengganti, input berubah pada replay, pemulihan tautan dari tiket lama, alasan pembatalan, Waiting-only termasuk formulir stale, tepat/kurang dari tiga pengikut, sudah terakhir, pengulangan, FIFO/ETA/daftar staf setelah pengurutan, serta rollback transaksi saat constraint tujuan gagal. Alur login, registrasi, panggil, hadir, selesai dan pembatalan staf yang sudah ada tetap lulus.
- Enam kasus migration terisolasi memakai koneksi SQLite `:memory:` tersendiri dengan data campuran dua layanan/status: seluruh field domain/event/settings lama dipertahankan, urutan diisi dari nomor, rollback belum terpakai aman, dan rollback ditolak sebelum DDL setelah beri giliran/transfer/perubahan slot. Fixture migration historis diperbarui agar tidak memanggil kode aplikasi baru pada schema lama.
- Runner MySQL `pbl_concurrency` lulus: registrasi/call/replay dua layanan yang sudah ada; transfer identik serentak; retry beri giliran bersamaan dengan call/registrasi; transfer versus cancel/call; dua operation transfer berbeda untuk sumber sama; transfer dua arah bersamaan; keunikan dan rentang slot urutan. Runner tetap memeriksa database disposable pada induk dan worker sebelum `migrate:fresh`; rahasia tiket transfer sintetis diteruskan lewat stdin, bukan argumen proses.
- `node --check public/app.js` dan `git diff --check` lulus. Review independen menemukan risiko respons polling masuk ketika dialog pilihan sudah terbuka; guard sebelum/sesudah fetch sekarang menunda pembaruan saat dialog pilihan/konfirmasi terbuka. Teks alasan baru juga ditampilkan pada rincian staf. Pemeriksaan ini bukan bukti interaksi browser.
- Metadata live Figma V2 mengidentifikasi dialog `39:301`/`39:432` dan layar Waiting/Called/Cancelled kedua layanan; tidak ditemukan layout lengkap transfer/beri giliran/alasan. Pembacaan berikutnya mencapai batas paket. Integrated browser gagal memulai, termasuk setelah reset; alat Windows browser juga gagal dengan `failed to write kernel assets`. Tidak ada canvas Figma yang diedit. Pemeriksaan visual desktop/mobile, keyboard/focus/Escape dan prototype links **belum dilakukan**. Handoff F12 tambahan disimpan di direktori desain akademik melalui INDEX; ini bukan pengganti update live.
- Automatic approval review awalnya menolak migration/maintenance operasional sebelum eksekusi karena belum ada izin rollout eksplisit. Pengguna kemudian memilih **Approve local database rollout** pada 18 November 2026. Pemeriksaan ulang memastikan MySQL lokal `pbl` pada port 3311, kedua kolom/migration belum ada, 9 tiket/24 event/1 settings, maintenance tidak aktif dan tanpa koneksi database lain. Setelah jeda request sementara, backup SQL baru disimpan dan checksum SHA-256 diverifikasi; hanya migration `2026_11_18_000001_add_customer_queue_options` diterapkan. Perbandingan sebelum/sesudah membuktikan seluruh field domain lama dari 9 tiket, 24 event dan 1 settings identik; `queue_order` sama dengan nomor awal dan relasi transfer lama null. Backup/laporan tersimpan privat pada `storage/local/backups/` yang diabaikan Git. Review helper juga memperbaiki jalur gagal: maintenance tidak dibuka kembali jika DDL sudah dimulai tetapi schema/preservasi belum terverifikasi, serta kegagalan dump tidak mencetak SQL pelanggan.
- Pemeriksaan baru setelah rollout: migration tercatat, kedua kolom tersedia, backfill sesuai dan maintenance kembali nonaktif. HTTP aplikasi yang sudah berjalan: home/login/CSS/JS **200**, dasbor tanpa login **302**, tautan tiket sintetis tidak valid **404**. Tidak ada tiket/event operasional yang ditambah untuk pengujian; hasil suite 64/681 dan concurrency sebelumnya dipakai kembali karena kode aplikasi tidak berubah. Service yang sudah berjalan tidak dihentikan atau dimulai ulang. Browser Figma dicoba kembali setelah pengguna membukanya, tetapi masih gagal memulai dengan error kernel assets yang sama; batas visual/prototype di atas tetap berlaku.

## Rekonsiliasi konteks — 18 November 2026

- Working tree awal bersih pada commit `95422e1` (17 November). Kode, schema, rute, controller, formulir dan pengujian dibandingkan dengan rekaman implementasi di S-SPEC. Cakupan dua antrean sesuai; nomor A global, settings/interval/grace bersama dan lifecycle lama tetap dipertahankan.
- Pemeriksaan baru: **15 tests, 174 assertions**, lulus memakai filter `(IndependentQueuesTest::test_(?!forward_migration|rollback)|TwoQueueHttpTest)` pada SQLite `:memory:`. Koneksi dipilih melalui environment proses dan guard membaca nama koneksi yang sudah di-resolve. Kasus mencakup FIFO/posisi/count/ETA/panggilan per layanan, jalur HTTP pelanggan/staf, penolakan tindakan/retry silang antrean dan panggilan kosong.
- Tidak ada service yang dimulai/dihentikan, database persisten yang diuji, atau migration/rollback operasional yang dijalankan. Kasus migration/rollback sengaja tidak dipilih. Hasil MySQL, concurrency, rollout lokal dan browser tanggal 17 November di bawah dipakai sebagai bukti historis untuk commit yang sama, bukan hasil pemeriksaan baru. Keadaan database lokal saat ini dan live Figma tidak diperiksa ulang.
- Perubahan hanya pada dokumentasi: availability proposal/U01, observasi historis D01, batas implementasi/U04, prioritas sumber S-SPEC/README dan discrepancy notes INDEX. Riwayat persetujuan, ID keputusan dan pertanyaan terbuka dipertahankan. Proposal revisi tidak dipromosikan menjadi persetujuan bisnis.
- Handoff V2 lokal dan direktori verifikasinya tetap tidak tersedia. `AGENTS.md.bad` masih terlacak Git; tidak dibaca sebagai panduan, diubah atau dikeluarkan dari tracking dalam tugas ini.

## Dua antrean — pemeriksaan 17 November 2026

- PHPUnit: **34 tests, 282 assertions**, lulus pada SQLite `:memory:` dan MySQL `pbl_testing`. Guard database tetap memeriksa koneksi yang sudah di-resolve sebelum RefreshDatabase.
- Cakupan baru meliputi pemilihan layanan wajib, FIFO/posisi/count/ETA/panggilan terakhir per layanan, pengelolaan staf dan konteks tab, pencarian/paginasi setelah polling, pembatalan/skip/penyelesaian, dan penolakan operation_id yang digunakan silang antrean, termasuk panggilan kosong.
- Migration diperiksa dengan data lama sintetis: nomor/hash akses/status/timestamp/event/counter dipertahankan; rollback menolak tiket Bawa Pulang maupun event panggilan kosong yang akan kehilangan jenisnya.
- Migration tambahan juga diterapkan pada database lokal `pbl` setelah backup SQL tersimpan dan SHA-256 file backup diverifikasi. Server HTTP proyek tidak aktif dan tidak ada koneksi database proyek lain sebelum rollout; maintenance sementara dipulihkan setelah selesai. Seluruh field domain lama dari 5 tiket, 17 event dan 1 settings dibandingkan sebelum/sesudah dan identik. Backup serta laporan hash disimpan privat pada `storage/local/backups/` yang diabaikan Git.
- MySQL `pbl_concurrency`: registrasi campuran serentak menghasilkan nomor global unik; FIFO satu layanan, panggilan silang layanan, replay operation_id, penolakan operation_id silang, serta replay panggilan kosong lulus. Runner memeriksa nama database pada proses induk dan worker sebelum menulis.
- Browser menggunakan **aplikasi Laravel sebenarnya** dengan database SQLite khusus `*_testing`, session/login/CSRF dan POST asli, bukan halaman hasil render statis. Empat pelanggan mendaftar berselang-seling ke kedua layanan. Panggilan A-002 Bawa Pulang tidak mengubah status/posisi A-001/A-003 Makan di Tempat; kedua tab hanya menampilkan tiket layanannya. Kedatangan, selesai, skip staf dan pembatalan pelanggan dijalankan melalui antarmuka.
- Selector keyboard (Space/ArrowRight) dan layout pelanggan 390 px serta staf 320/1366 px diperiksa tanpa overflow horizontal; aset pada halaman pelanggan termuat. Pemeriksaan JavaScript dan diff whitespace lulus. Referensi staf diperoleh dari design context Figma; selector/halaman pelanggan diperiksa langsung melalui browser saat kuota MCP habis.

Nomor A global, settings bersama dan tahapan lama sengaja dipertahankan. Hasil ini tidak memvalidasi aturan operasional restoran, konvensi nomor M/B, ETA adaptif, kuota atau emergency controls, dan bukan uji beban produksi. Rollback MySQL hanya boleh dilakukan setelah seluruh penulisan dihentikan; pemeriksaan awal migration bukan penghalang terhadap penulis bersamaan selama DDL.

## Hasil awal

- PHPUnit: 15 tests, 77 assertions, lulus pada SQLite awal dan MySQL khusus pbl_testing.
- MySQL concurrency: 10 proses registrasi serentak menghasilkan nomor unik; dua replay satu operation memanggil satu tiket; dua operation berbeda memanggil FIFO 2 dan 3.
- Blade view compilation dan node --check public/app.js lulus.
- Browser: registration tanpa telepon, status tiket/near-turn, dialog cancellation dan mobile viewport diperiksa.

HTTP live: CSRF tanpa token ditolak (419); existing staff login, dashboard, call, arrive, complete, dan fragment polling lulus. Browser mobile: stepper, registrasi, hasil selesai, konfirmasi dan hasil cancellation diperiksa. Rate-limit login dipisah dari polling dan memiliki regression test. Tidak ada klaim audit keamanan lengkap, uji Linux, pengujian beban produksi, akurasi ETA, atau penelitian usability yang selesai.

## Traceability penilaian

| Rubrik | Bobot dalam matakuliah | Bukti dan pekerjaan |
| --- | --- | --- |
| SIP1 | 50% | Problem/observasi, batas data, kebutuhan turis/operator; lengkapi traceability sumber primer+sekunder |
| SIP2 | 50% | Ide digital, manfaat dan feasibility; lengkapi perbandingan solusi |
| IMK1 | 50% | Main-flow prototype; hubungkan prototype dan lakukan evaluasi usability |
| IMK2 | 50% | Token visual dan alur konsisten; lengkapi persona/rationale |
| DPPL1 | 30% | Scrum/backlog; use-case diagram dan deskripsi perlu dilengkapi |
| DPPL2 | 30% | Activity/sequence sesuai use-case perlu dilengkapi |
| DPPL3 | 40% | Class/ERD awal dalam design.md; review kelengkapan notasi/atribut/operasi |
| PWF1 | 60% | Migration/model dan foreign key berjalan; cocokkan diagram lengkap |
| PWF2 | 40% | Registration/status/dashboard berjalan dan mengikuti entity |

## Strategi

Uji state transition legal/ilegal, FIFO/skip/cancel, optional phone, XSS escaping, private token dan authorized access, deadline boundary, midnight, unknown ETA, retry kosong, lintas staf, dan race arrival/cancel. MySQL concurrency script memakai database disposable sendiri. Verifikasi keyboard/mobile/desktop, polling offline/reconnect, dan error states. Gunakan data buatan; lakukan black-box dan SUS dengan peserta yang benar-benar dilibatkan, lalu laporkan batas sampel.

Pemeriksaan keselamatan: DB_URL dipaksa kosong pada PHPUnit dan guard membaca nama database yang sudah di-resolve sebelum RefreshDatabase. Concurrency script menonaktifkan URL dan memverifikasi SELECT DATABASE(). Start script memakai --quiet agar token tiket tidak muncul pada output access log Artisan.

Startup dan shutdown lokal: scripts/start.ps1 berhasil memulai database tersendiri dan server; home/up 200, tiket sintetis tidak valid 404. Output --quiet tetap kosong setelah request, sehingga URL tiket tidak tercetak. scripts/stop-database.ps1 berhasil SHUTDOWN secara graceful. Browser mobile cancellation dan result berhasil; desktop geometry pada 1366 tidak overflow dan seluruh ikon termuat, tetapi screenshot viewport besar dibatasi renderer browser. Tampilan staf diverifikasi lewat HTTP/Blade tests, belum review visual penuh di browser.
