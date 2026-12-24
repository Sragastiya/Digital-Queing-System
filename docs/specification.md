# Spesifikasi dan catatan keputusan

## Penyempurnaan pra-demo (salin tautan, lokalisasi error, perbaikan polling, dan data demo) — 24 Desember 2026

Penyempurnaan kualitas demo pada commit `a12b62b` tanpa mengubah aturan bisnis inti atau schema database:

- **Salin tautan tiket pelanggan:** halaman tiket aktif (`Waiting`, `Called`, `Arrived`) menampilkan tombol dwibahasa **Salin tautan tiket** / **Copy ticket link** (`data-copy-link="current"` pada `resources/views/customer/ticket.blade.php`, disembunyikan bila JavaScript nonaktif) yang menyalin `location.origin + location.pathname` melalui `navigator.clipboard` dengan fallback `execCommand('copy')` untuk demo HTTP LAN serta pemulihan fokus dan pengumuman `aria-live="polite"`.
- **Tautan privat satu kali setelah tambah manual staf:** `POST /staf/tambah` (`StaffQueueController::store`) mem-flash `created_ticket_link` satu kali ke sesi untuk ditampilkan di atas papan dasbor (`resources/views/staff/dashboard.blade.php`) lengkap dengan kolom baca-saja dan tombol salin. Token mentah tetap tidak disimpan di database, tidak muncul pada `/staf/status`, dan halaman `/staf` mengirim header `Cache-Control: no-store, private` serta `Referrer-Policy: no-referrer`.
- **Lokalisasi penuh error pelanggan (`F9`):** seluruh pesan `ValidationException` yang dapat dicapai pelanggan pada `QueueService` dan `QueueOperationMode::label()` dipindahkan ke `lang/{id,en}/queue.php` agar mode Inggris tidak menampilkan pesan error berbahasa Indonesia.
- **Proteksi redirect polling:** permintaan polling `fetch()` pada `public/app.js` dan tiga endpoint polling JSON (`/antrean/status`, `/tiket/{token}/status`, `/staf/status`) menandai `X-Requested-With: XMLHttpRequest` sehingga `StartSession::storeCurrentUrl()` tidak menimpa `_previous.url` pada halaman `no-referrer` ketika terjadi error validasi.
- **Data demo sintetis:** perintah `php artisan pbl:demo-seed [--fresh] [--save-links]` (`DemoQueueSeederService`) mengisi kondisi pertengahan shift sintetis (EWMA dinamis aktif, data ringkasan per jam hari ini WITA, tiket aktif/batas habis, dan pemberitahuan pembatalan D05) sambil menolak eksekusi di `production`, mempertahankan akun staf (`users`), dan menjaga token keluar dari stdout.

## Ringkasan jumlah antrean per jam (F11 backend & UI) — 2 Desember 2026

Pengguna menyetujui D13 untuk melengkapi F11 (S-PROP-REV p. 19), meliputi backend agregasi dan antarmuka staf pada commit `255053a`:

- **Rute terautentikasi:** `GET /staf/ringkasan` (`staff.summary`) dengan `Cache-Control: no-store, private`; mendukung respons HTML (`resources/views/staff/summary.blade.php`) maupun JSON (`Accept: application/json`).
- **Agregasi WITA tanpa migration:** `HourlySummaryService::forDate()` mengonversi tanggal WITA (`Asia/Makassar`) ke rentang UTC yang tepat dan mengelompokkan tiket menurut jam lokal WITA (`00.00`–`24.00`) di PHP agar SQLite dan MySQL identik lintas tengah malam UTC.
- **Filter dan opsi jam:** mendukung query `tanggal` (`YYYY-MM-DD`, default hari ini WITA), `queue_type` (`dine_in`/`takeaway`, default semua layanan), dan `semua_jam` (`0`/`1`, default hanya menampilkan jam dengan `>= 1` tiket; `semua_jam=1` menampilkan seluruh 24 jam).
- **Ringkasan bebas PII:** memuat total harian, rincian per layanan (`dine_in`, `takeaway`), total orang, rincian status (`active`, `completed`, `skipped`, `cancelled`), jam tersibuk (`peak_hour` beserta `tied_hours`), dan `bar_percent` per jam tanpa memuat nama, telepon, atau hash token pelanggan.
- **Antarmuka staf & navigasi:** `layout.blade.php` menambahkan tautan `Ringkasan per jam` (`public/design/summary.svg`) dengan status aktif (`nav-active`, `aria-current="page"`) di samping `Kelola antrean`; `staff/summary.blade.php` menampilkan form filter (`tanggal`, `queue_type`, `semua_jam`) + tautan `Reset`, 4 kartu metrik harian (total antrean/orang, jam tersibuk termasuk kondisi seri, rincian layanan, dan status), tabel distribusi per jam dengan indikator batang CSS murni, serta tampilan kondisi kosong. Frame terpisah F11 pada Figma V2, inspeksi visual browser langsung `390px`/desktop, dan uji ulang MySQL `pbl_testing` masih menunggu sesuai `docs/verification.md`.

## Alasan jeda/penutupan dan perkiraan buka kembali saat Penuh (F10 & F13) — 30 November 2026

Pengguna menyetujui D12 untuk melengkapi F10 dan F13 (S-PROP-REV §6.2.6 dan Alur #10):

- **Alasan jeda dan penutupan (`F10`):** saat staf memilih **Jeda** atau **Tutup** di panel operasional (`POST /staf/operasional/status`), sistem mewajibkan pilihan alasan preset sesuai mode (`QueueOperationReason`: penyiapan dapur/stok, gangguan singkat, istirahat staf, atau lainnya untuk jeda; jam tutup, stok habis, gangguan berat, atau lainnya untuk tutup) dengan label dwibahasa ID/EN, ditambah catatan tambahan opsional (`max 160` karakter). Alasan dan catatan tampil di dasbor staf, halaman pendaftaran (`/` dan `/antrean/status`), serta halaman tiket (`/tiket/{token}` dan `/tiket/{token}/status`), lalu otomatis dibersihkan saat layanan dibuka kembali ke `open`.
- **Perkiraan buka kembali saat Penuh (`F13`):** saat layanan berstatus `full` (kuota tiket aktif) atau `eta_limit` (batas perkiraan tunggu), `WaitEstimateService::reopenEstimate()` menghitung perkiraan buka kembali secara dinamis dari laju EWMA / nilai awal yang sudah ada:
  - **Kuota penuh:** menghitung `slotsToClear = active_count - quota + 1` (Bawa Pulang: `slotsToClear × t_TA`; Makan di Tempat: jumlah `party_size` dari `slotsToClear` tiket aktif terdepan dengan prioritas `Arrived → Called → Waiting` dikali `w_DI`).
  - **Batas ETA terlampaui:** menggunakan `max(1, projected - max_eta_minutes)`.
  - Ditampilkan sebagai rentang kelipatan 5 menit beserta perkiraan jam WITA (`wita_window`). Jika laju/nilai awal belum tersedia, sistem menampilkan `Belum dapat diperkirakan` tanpa mengarang angka; jika perkiraan jatuh pada atau setelah batas tutup harian, sistem menandai `past_cutoff` dan menampilkan pemberitahuan terkait.
- **Migration:** `2026_11_30_000003_add_operation_reasons` menambahkan `operation_reason` dan `operation_note` (nullable) pada `queue_settings`.

## Kapasitas pemrosesan Bawa Pulang (F6 backend & UI) — 30 November 2026

Pengguna menyetujui D11 untuk melengkapi F6 (S-PROP-REV §6.2.1), meliputi backend pada commit `c4ea723` dan antarmuka dasbor staf pada commit `ddaad59`:

- **FIFO Makan di Tempat tetap ketat:** mengikuti D09, tidak ada bypass rombongan kecil melewati rombongan besar.
- **Definisi slot kapasitas Bawa Pulang:** tiket Bawa Pulang berstatus `Called` dan `Arrived` dihitung sebagai sedang diproses (memanggil langsung memesan slot agar staf tidak memanggil melebihi kapasitas dapur/kasir). Transisi ke status terminal (`Completed`, `Skipped`, atau `Cancelled`) membebaskan slot.
- **Nilai awal kosong (`null`):** sistem tidak mengasumsikan kapasitas restoran secara bawaan; staf mengatur atau mengosongkan batas melalui `POST /staf/pengaturan/kapasitas` (`takeaway_processing_capacity`).
- **Penegakan serentak:** di bawah kunci `queue_settings`, panggilan manual Bawa Pulang ditolak saat `processing_count >= limit`, panggilan otomatis D05 untuk Bawa Pulang ditahan bila kapasitas masih penuh setelah pembatalan, sedangkan replay `operation_id` panggilan yang sudah berhasil serta panggilan Makan di Tempat tidak terpengaruh.
- **Data tampilan, polling & antarmuka staf:** `StaffQueueController` mengirimkan `takeawayCapacity` ke view dasbor dan `takeaway_capacity` pada respons JSON `/staf/status` (`available`, `limit`, `processing_count`, `full`). `staff/partials/board.blade.php` menampilkan pemakaian slot saat ini dan menonaktifkan tombol panggil Bawa Pulang ketika penuh; `staff/dashboard.blade.php` menyediakan panel pengaturan kapasitas Bawa Pulang beserta penjelasan fungsi batas slot, diverifikasi melalui assertion antarmuka pada `TakeawayCapacityTest` (SQLite `:memory:`). Uji MySQL (`pbl_testing`/`pbl_concurrency`), inspeksi visual browser, dan validasi nilai operasional restoran tetap menunggu.
- **Migration:** `2026_11_30_000002_add_takeaway_processing_capacity` menambahkan kolom nullable `takeaway_processing_capacity` pada `queue_settings`.

## Batas jumlah orang dan penomoran M/B per layanan (F2) — 30 November 2026

Pengguna menyetujui D10 untuk melengkapi F2 (S-PROP-REV §6.2.1 dan §6.2.2):

- **Batas jumlah orang pelanggan (`1–10`):** pendaftaran mandiri di `/antrean` membatasi `party_size` antara `1` dan `10` untuk kedua layanan (Makan di Tempat dan Bawa Pulang). Input di atas 10 ditolak dengan pesan dwibahasa (ID/EN) yang meminta pelanggan menghubungi staf secara langsung; formulir pelanggan juga menampilkan batas stepper `max="10"` dan teks panduan.
- **Penambahan manual oleh staf:** rute `/staf/tambah` tetap mengizinkan `party_size` hingga batas penyimpanan (`65535`) agar staf dapat mendaftarkan rombongan lebih dari 10 orang yang menghubungi staf.
- **Penomoran independen `M-001` / `B-001`:** setiap layanan memiliki counter masing-masing (`next_dine_in_number` dan `next_takeaway_number`) tanpa reset tengah malam, menghasilkan `M-001, M-002, …` untuk Makan di Tempat dan `B-001, B-002, …` untuk Bawa Pulang. Karena ini masih tahap prototipe tanpa database operasional produksi, penomoran lama `A-…` tidak dipertahankan. Kolom `next_number` tetap berfungsi sebagai urutan `queue_order` yang monoton lintas layanan untuk menjaga urutan FIFO dan beri giliran.
- **Pencarian staf sadar-prefiks:** pencarian nomor pada dasbor staf hanya mencocokkan prefiks yang sesuai dengan tab layanan aktif (`M-…` pada Makan di Tempat, `B-…` pada Bawa Pulang) atau angka tanpa prefiks, sehingga `M-001` pada tab Bawa Pulang tidak keliru mencocokkan `B-001`.
- **Migration:** `2026_11_30_000001_add_service_ticket_numbering` menambahkan `next_dine_in_number` dan `next_takeaway_number` pada `queue_settings`, mengganti indeks unik `number` menjadi `(queue_type, number)`, dan menolak rollback bila kedua layanan sudah memiliki angka tiket yang sama. Validasi kebijakan batas 10 orang bersama pihak restoran tetap terbuka pada U06.

## Status operasional restoran dan batas pendaftaran — 27 November 2026

D09 mempertahankan FIFO untuk Makan di Tempat. Jika rombongan terdepan belum muat, staf menunggu meja yang sesuai. Kapasitas penyiapan Bawa Pulang masih menunggu definisi slot dan arti opsi gabung/pisah.

- **Jeda** berlaku untuk kedua layanan. Tiket aktif dipertahankan. Pendaftaran, panggilan manual dan otomatis, konfirmasi hadir, lewati/perpanjang, pindah layanan dan beri giliran berhenti. ETA disembunyikan dan sisa waktu hadir berhenti berjalan. Staf bisa menyelesaikan tiket Hadir. Pembatalan yang sudah diizinkan tetap tersedia tanpa panggilan otomatis susulan. Saat dilanjutkan, deadline yang masih aktif digeser sesuai lama jeda. Tiket yang sudah terlambat tetap terlambat.
- **Tutup** membatalkan tiket Menunggu dan Dipanggil dengan alasan penutupan restoran dan event per tiket. Hadir dapat diselesaikan. Buka kembali mengizinkan pendaftaran baru sesuai jam dan kuota. Riwayat pembatalan tetap tersimpan.
- **Jam pendaftaran** opsional dan berlaku setiap hari dalam WITA. Staf memilih jam buka dan tutup serta batas 30–60 menit sebelum tutup. Tepat pada batas itu dan di luar jam penerimaan, pendaftaran mandiri, tambah manual, dan pindah layanan ditolak. Panggilan dan penyelesaian tiket yang sudah ada tetap tersedia bila status operasional Berjalan. Jadwal jam ini hanya mengatur pendaftaran dan tidak membatalkan tiket secara otomatis. Jam tutup boleh melewati tengah malam.
- **Batas perkiraan tunggu** opsional per layanan dan dapat diatur staf bersama kuota tiket. Pendaftaran berhenti bila perkiraan untuk pemohon berikutnya sebelum pembulatan melampaui batas. Jika perkiraan belum diketahui, kuota tiket tetap berlaku. Batas ETA dan kuota tiket dapat dikosongkan. Tidak ada angka operasional bawaan atau perkiraan jam buka kembali saat layanan Penuh.

## Kuota pendaftaran dan pratinjau panggilan — 27 November 2026

F13 menerapkan kuota tiket aktif per layanan. Status Waiting, Called dan Arrived memakai kuota. Status terminal membebaskan slot. Pendaftaran menjadi **Penuh** ketika jumlah tiket aktif mencapai atau melebihi kuota dan kembali **Buka** ketika jumlahnya turun di bawah kuota. Staf mengatur tiap layanan secara terpisah. Nilai kosong mempertahankan pendaftaran tanpa kuota sampai nilai dipilih. Angka 30/20 dalam proposal masih memerlukan validasi.

Batas berlaku untuk tiket baru dari pelanggan, penambahan oleh staf dan tiket tujuan saat pindah layanan. Penolakan tidak menghabiskan nomor atau membatalkan tiket asal. Retry sah tetap mengembalikan hasil yang tercatat meski kuota kini penuh. Halaman pendaftaran memantau status Buka/Penuh tanpa membuang isian. Penuh membatasi pendaftaran saja, sehingga staf tetap bisa memanggil atau menyelesaikan tiket yang sudah ada.

F6 menampilkan nomor dan jumlah orang pada tiket Waiting berikutnya di dasbor, mengikuti urutan layanan sebelum filter dan paginasi daftar. Staf Makan di Tempat memeriksa kecocokan meja sebelum memanggil. Sistem memeriksa ulang kandidat dalam transaksi, agar klik pada pratinjau lama tidak memanggil rombongan lain. FIFO, check-in, penyelesaian, dan panggilan otomatis D05 tetap berlaku.

D09 di atas melengkapi F10 dan F13. Kapasitas pemrosesan Bawa Pulang belum diterapkan.

## Kedatangan terlambat dan tiket dilewati — 27 November 2026

Pengguna menyetujui aturan F7 yang dicatat pada D07. Panggilan baru memberi batas hadir awal 15 menit (default Makan di Tempat) atau 10 menit (Bawa Pulang), termasuk ketika dipanggil otomatis oleh D05. Deadline yang sudah tersimpan pada tiket tidak dihitung ulang. Halaman pelanggan memperingatkan saat waktu tersisa lima menit dan menunjukkan **Waktu habis** jika deadline terlewati. Tiket tetap **Dipanggil** sampai staf bertindak atau pelanggan membatalkannya.

Pada atau setelah deadline, staf dapat memilih **Lewati**, memberikan satu kali **Perpanjang 15 menit** sejak tindakan disetujui, atau tetap mengonfirmasi kedatangan. Perpanjangan memperbarui deadline tanpa mengganti waktu panggilan, nomor tiket atau urutan antrean. Status **Dilewati** bersifat akhir. Halaman pelanggan menampilkan alasan tidak hadir dan tautan untuk mengambil nomor baru di akhir antrean. Riwayat pembatalan lama dengan alasan `skipped` atau `no_show` tetap terbaca sebagai riwayat lama.

Staf dapat membatalkan tiket aktif dengan alasan tersendiri, termasuk permintaan pelanggan yang kehilangan tautan, gangguan layanan, atau alasan lainnya. Staf tetap dapat membatalkan setelah check-in. D05 hanya berlaku saat pelanggan membatalkan tiket Called. Status Dilewati tidak masuk sampel ETA yang hanya menggunakan tiket Completed. F7 tidak membutuhkan migration. Penghentian hitung mundur saat jeda mengikuti D09.

## Estimasi waktu tunggu dinamis dan berbobot jumlah orang — 25 November 2026

Pengguna menyetujui implementasi estimasi waktu tunggu dinamis dan berbobot jumlah orang (D06) berdasarkan S-PROP-REV §6.2.3 dengan penegasan aturan berikut:

- **Sampel per layanan:** menggunakan maksimal 10 tiket `Completed` terakhir per layanan yang memiliki `called_at` dan `completed_at` serta selesai dalam 60 menit terakhir. Tiket `Cancelled` (termasuk `skipped`/`no_show`/`service_switch`) tidak dihitung.
- **Rata-rata bergerak berbobot (EWMA):** kedua layanan memakai `0,3 × data_terbaru + 0,7 × nilai_sebelumnya` atas selang antar-panggilan (`called_at` berurutan) dari sampel tersebut. Pada Makan di Tempat (`w_DI`), setiap selang dibagi `party_size` tiket sebelumnya (rombongan yang mengosongkan meja); pada Bawa Pulang (`t_TA`), selang dihitung per tiket tanpa bobot jumlah orang.
- **Nilai awal opsional per layanan:** bila sampel selesai dalam 60 menit terakhir kurang dari 3 tiket, sistem memakai nilai awal yang dikonfigurasi staf (`dine_in_seed_minutes` menit/orang untuk Makan di Tempat, `takeaway_seed_minutes` menit/tiket untuk Bawa Pulang). Keduanya default `null` sehingga menampilkan `Belum tersedia` sampai dikonfigurasi atau tersedia minimal 3 sampel selesai.
- **Tampilan rentang dan jumlah orang di depan:** estimasi mentah (`total orang di depan × w_DI` untuk Makan di Tempat; `jumlah tiket di depan × t_TA` untuk Bawa Pulang) ditampilkan sebagai rentang `0,8×` sampai `1,2×` dibulatkan ke kelipatan 5 menit terdekat (`0` bila 0 di depan, `± X` bila batas bawah dan atas sama). Halaman tiket pelanggan juga menampilkan total orang di depan; payload JSON status tetap bebas dari nama, telepon, dan hash akses.
- **Migration:** `2026_11_25_000001_add_service_estimate_seeds` menambahkan kolom nilai awal opsional pada `queue_settings` tanpa mengubah data lama. Migration belum dijalankan pada database lokal operasional.

## Pemberitahuan pembatalan dan panggilan otomatis — 18 November 2026

Pengguna menyetujui D05. Dasbor menampilkan lima pembatalan terbaru yang dilakukan pelanggan setelah dipanggil, dengan nomor tiket, jenis layanan dan waktu. Kedua layanan tampil pada panel yang sama, terpisah dari filter dan paginasi daftar. Pemberitahuan berasal dari riwayat dan tetap terlihat setelah muat ulang. Jika ada panggilan pengganti otomatis, nomor penggantinya ikut ditampilkan.

Staf dapat mengaktifkan panggilan otomatis secara terpisah per layanan. Pengaturan awal nonaktif. Jika aktif, pembatalan pelanggan dari status Called memanggil satu Waiting berikutnya dalam urutan layanan yang sama, dengan batas hadir baru dari pengaturan yang sudah berlaku. Pembatalan dan panggilan dicatat dalam satu transaksi. Antrean kosong saat pembatalan tidak menjadwalkan panggilan kemudian; retry pembatalan yang sama tidak memanggil tiket tambahan. Pembatalan Waiting, pembatalan oleh staf, dan perpindahan layanan tidak memicu panggilan otomatis. Panggilan manual tetap tersedia sebagai tindakan staf tersendiri.

## Pilihan antrean pelanggan — 18 November 2026

Permintaan pengguna dalam percakapan ini secara eksplisit mengizinkan backend, UI pelanggan dan pembaruan Figma V2 untuk pilihan pada S-PROP-REV §6.2.5/F12. Pengguna mengonfirmasi dua rincian yang belum dijelaskan proposal: pindah layanan/beri giliran **hanya saat Waiting**, dan beri giliran dapat diulang dengan konfirmasi baru. Ini menggantikan penundaan kedua fitur pada rekaman 17 November di bawah, tanpa menerima seluruh aturan proposal atau menyatakan validasi restoran selesai.

- **Tetap di antrean:** tutup pilihan tanpa penulisan database.
- **Pindah layanan:** tiket asal menjadi Cancelled dengan alasan `service_switch`; satu tiket Waiting baru dibuat pada akhir antrean tujuan, dengan nomor A global baru dan data pelanggan yang sama. Nomor, jenis, hash akses dan riwayat asli tetap tersimpan. Pelanggan diarahkan ke tautan privat baru; halaman tiket lama juga menyediakan akses ke tiket pengganti.
- **Beri giliran:** pindah ke belakang hingga tiga tiket Waiting berikutnya pada layanan yang sama. Jika kurang dari tiga, pindah ke akhir; jika tidak ada, tampilkan penjelasan tanpa mengubah posisi. Nomor dan tautan tiket tetap. Setiap konfirmasi berbeda boleh mengulangi tindakan; retry operation_id yang sama tidak memindahkan lagi.
- **Batalkan antrean:** tetap tersedia pada Waiting/Called, wajib memilih Terlalu lama (`too_long`), Sudah dapat tempat lain (`found_elsewhere`), Rencana berubah (`plans_changed`), atau Lainnya (`other`). Tidak ditambahkan isian bebas. Alasan `customer` lama dan alasan staf tetap terbaca tanpa ditulis ulang.

Nomor tampilan bukan lagi kunci pengurutan setelah beri giliran: `queue_order` menyimpan posisi relatif. Panggilan berikutnya, daftar staf, posisi dan ETA menggunakan urutan yang sama, tetap dibatasi layanan. Tiket baru masuk di akhir; Called/Arrived tidak ikut dipindah. Lifecycle, nomor global, grace/deadline, ETA interval, beberapa Called sekaligus dan tindakan staf tetap berlaku. Transfer memang mengurangi satu Waiting pada asal dan menambah satu Waiting pada tujuan; panggilan biasa tetap independen.

Perpindahan, counter dan event dilakukan atomik dengan mutex settings → tiket. Event transfer menghubungkan tiket asal/pengganti; token pengganti diturunkan dengan HMAC dari rahasia asal, operation_id dan application key agar retry mendapat tautan yang sama, tanpa menyimpan token plaintext. Pertahankan application key; rotasi key memerlukan strategi terpisah untuk pemulihan tautan dari tiket lama. Migration tambahan mengisi `queue_order = number` pada data lama; rollback menolak jika pengurutan/transfer sudah digunakan.

Kode dan pengujian terisolasi tersedia; migration operasional diaktifkan setelah persetujuan rollout eksplisit pengguna pada 18 November 2026, dengan backup SQL terverifikasi dan seluruh field domain lama dipertahankan. Metadata live V2 membuktikan dialog lama `39:301`/`39:432`, tetapi belum memuat seluruh pilihan F12. Connector mencapai batas kuota dan kedua alat browser gagal memulai; pembaruan canvas, pemeriksaan visual desktop/mobile dan interaksi keyboard belum dapat diselesaikan. UI aplikasi memperluas komponen/style yang sudah ada dan menyediakan halaman pilihan tanpa JavaScript. Batas verifikasi rinci ada pada `docs/verification.md`.

## Dua antrean operasional — 17 November 2026

Permintaan pengguna pada tugas ini mengizinkan perubahan backend, schema, dan antarmuka untuk memisahkan Makan di Tempat (`dine_in`) dan Bawa Pulang (`takeaway`). Registrasi harus memilih layanan; jenis tiket tetap melekat selama siklusnya. FIFO, posisi, jumlah menunggu, panggilan terakhir, daftar/pelanggan aktif, pencarian, paginasi, dan tindakan staf dibatasi pada layanan yang dipilih. Tautan privat menentukan jenis tiket pelanggan; parameter URL tidak dapat memindahkannya ke antrean lain.

Pemisahan mempertahankan konvensi yang sudah berjalan: nomor global `A-…`, singleton settings/counter, interval ETA, batas hadir, serta Waiting → Called → Arrived → Completed. Data antrean meja lama dibaca sebagai Makan di Tempat tanpa mengubah nomor, hash akses, status, timestamp atau riwayat. Pada Bawa Pulang, antarmuka penyelesaian memakai teks netral layanan selesai oleh staf; tidak ditambahkan tahap penyiapan pesanan atau transisi langsung Called → Completed.

Figma V2 menjadi referensi visual selector pelanggan, identitas layanan pada tiket dan tab staf. Nomor M/B, batas hadir take-out baru, perhitungan ETA adaptif, kuota, kapasitas, perpindahan jenis, beri giliran, serta emergency controls tidak menjadi bagian perubahan ini. Perbedaan tersebut tidak dianggap sebagai persetujuan aturan usulan. Pengaturan interval lama masih berlaku untuk kedua antrean; estimasi memakai jumlah Waiting pada layanan tiket, bukan seluruh restoran.

Setiap event, termasuk panggilan kosong, menyimpan jenis antrean untuk menjaga retry tidak mengoperasikan layanan lain. Transaksi tetap memakai urutan kunci settings → tiket dan retry yang sudah ada. Schema baru bersifat tambahan; rollback ditolak jika data tiket atau event non-dine-in akan kehilangan klasifikasinya.

## Sumber dan prioritas

Panduan kanonis berada di `Z:\Projects\Project Based Learning\AGENTS.md` (`\\TRUENAS\Vault\Projects\Project Based Learning\AGENTS.md`); lokasi sumber mengikuti `INDEX.md` di direktori tersebut. Untuk lingkup yang berlaku, urutan kewenangan ialah instruksi pengguna/keputusan yang disetujui dengan provenance, perubahan penguji yang penerimaannya terbukti, revisi proposal/laporan yang secara eksplisit diterima atau ditetapkan, lalu referensi historis yang kompatibel. Rincian keputusan dan pertanyaan terbuka mengikuti `DECISIONS.md`. Tidak ada presentasi yang saat ini ditetapkan sebagai sumber otoritatif.

INDEX mencatat S-PROP-REV (proposal revisi 29 halaman) sebagai sumber yang tersedia; penerimaan aturan spesifik dan cakupan penggantiannya belum ditetapkan. Keberadaannya tidak menyetujui seluruh usulan. Rubrik mengatur bukti penilaian; Figma menjadi referensi visual, bukan kewenangan aturan bisnis. Implementasi diverifikasi dari kode/schema dan pemeriksaan yang relevan.

Pada tabel implementasi awal di bawah, D = presentasi historis `A\Draf_Presentasi_PBL_3B4.pptx`, P = proposal historis 19 halaman (`S-PROP`), R = rubrik Semester 3 (`S-RUBRIC`), F = referensi Figma dalam INDEX. A menunjuk direktori akademik kanonis di atas. Sitasi D/P dipertahankan sebagai provenance prototipe awal, bukan urutan kewenangan saat ini; jangan memulihkan direktori `reference/` yang sudah dipensiunkan.

| Kebutuhan | Sumber | Implementasi awal |
| --- | --- | --- |
| QR/tautan browser, ambil nomor | D3,7; P F1-F2 | Halaman `/`; URL dapat dijadikan tujuan QR |
| Posisi/status/perkiraan | D3,10; P F3,F8 | Tautan privat, polling 5 detik, interval dapat diatur |
| Giliran hampir tiba | P F4, tidak dihapus oleh D | Indikator ketika <=2 antrean menunggu di depan; threshold usulan |
| Pilihan/pembatalan pelanggan | D4,6,10; F; S-PROP-REV §6.2.5/F12 dan persetujuan 18 November | Tetap, pindah layanan, beri giliran, batal dengan alasan; aturan status mengikuti rekaman 18 November |
| Login dan daftar staf | D6,11; P16 | Session login, pencarian/filter/paginasi |
| Panggil/hadir/selesai | D3,7,11; P F5-F6 | FIFO; beberapa Called; hadir oleh staf; selesai saat diarahkan ke meja |
| Lewati/tidak hadir | D7,11; S-PROP-REV §6.2.4/F7 dan D07 | Dilewati jika staf melewati tiket yang sudah habis waktu; tidak ada pemulihan posisi |
| Tambah oleh staf | P3; F; tidak dihapus oleh D | Form menggunakan validasi dan urutan yang sama |
| Riwayat dan waktu | D9; P16 | Event dan timestamp dalam transaksi yang sama |

## Keputusan pengguna

- Nama/jumlah orang wajib; telepon opsional.
- Beberapa pelanggan boleh Called sekaligus.
- Completed berarti diarahkan ke meja, bukan selesai makan.
- Skip berarti dikeluarkan; kembali memerlukan tiket baru.
- ETA = jumlah Waiting di depan x interval konfigurasi. Tanpa interval, tampilkan belum tersedia.
- November 3 menargetkan paket desain Stage 1; implementasi tidak menggantikan bukti pemodelan.

Catatan cakupan historis: keputusan Completed sebagai diarahkan ke meja berasal dari prototipe antrean meja. Rekaman implementasi 17 November di atas mempertahankannya untuk Makan di Tempat dan memakai label layanan selesai oleh staf untuk Bawa Pulang, tetap melalui Arrived. Ini tidak menetapkan kapan pesanan Bawa Pulang dianggap diserahkan/diambil; detail operasional tersebut tetap terbuka pada U04. Keputusan awal dan riwayat persetujuannya tidak diganti oleh kecocokan dengan kode.

## Default teknis/usulan yang belum divalidasi restoran

- Default batas hadir awal 15 menit Makan di Tempat dan 10 menit Bawa Pulang. Waktu habis tidak mengubah status otomatis. Lihat D07 untuk opsi staf.
- Near-turn <=2 Waiting di depan. Polling 5 detik. Batas panjang nama 120, telepon 40; jumlah orang positif, maksimum penyimpanan 65535 bukan kebijakan restoran.
- Nomor naik terus tanpa reset tengah malam. UTC disimpan, WITA ditampilkan.
- Nomor terakhir dipanggil bukan satu-satunya pelanggan yang boleh datang.
- Telephone tidak digunakan untuk OTP, pemblokiran duplikasi, atau SMS. Tujuan pengumpulan dan kebutuhan retensinya tetap harus divalidasi.

## Konflik dan validasi

Proposal historis S-PROP F2 menyebut nama+jumlah orang; prose menyebut nama+telepon. Figma menggabungkan keduanya. Pilihan pengguna menjadi baseline prototipe dan harus dibawa ke validasi stakeholder.

Validasi bersama narasumber batas hadir 15/10 menit, penanganan pelanggan terlambat, beberapa panggilan serentak, tujuan telepon, batas ukuran rombongan, nilai awal ETA, ambang near-turn, dan kebijakan data sebelum penggunaan operasional. Observasi awal dilakukan saat sepi.

F9 antarmuka dwibahasa pelanggan (`id`/`en`) telah diterapkan pada commit `ccea18b` (`SetCustomerLocale`, `lang/{id,en}/queue.php`, `BilingualUiTest`); F11 ringkasan per jam (backend dan UI staf di `GET /staf/ringkasan`) telah diterapkan pada commit `255053a` sesuai D13 (frame Figma V2, pemeriksaan browser langsung, dan uji MySQL masih menunggu). F2 (`1–10` pelanggan & nomor `M`/`B`), F6 (kapasitas pemrosesan Bawa Pulang), F10 (mode/jam/alasan operasional), dan F13 (kuota/batas ETA/perkiraan buka kembali) tersedia sesuai D08–D12, dengan nilai parameter operasional tetap menunggu validasi restoran. Tidak termasuk menu, pembayaran, reservasi jauh hari, integrasi kasir, banyak restoran, pemantauan meja otomatis, atau analitik lanjutan.

## Tahap berikutnya

Lengkapi diagram use-case/aktivitas/sequence dan prototype klik untuk seluruh alur utama, validasi bersama narasumber, kemudian evaluasi fungsional/usability/SUS. Jangan menyebut seluruh deliverable Stage 1 atau validasi selesai hanya karena aplikasi dapat berjalan.
