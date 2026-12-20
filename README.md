# Antrean Digital

Aplikasi Project Based Learning (PBL) untuk mengelola dua antrean kunjungan pada satu restoran di Kuta: **Makan di Tempat** dan **Bawa Pulang**. Kedua antrean memiliki urutan, posisi, jumlah menunggu, panggilan, dan pengelolaan staf masing-masing. Dibangun menggunakan Laravel 13, PHP 8.3+, MySQL 8.4, Blade, CSS, dan JavaScript biasa. Aplikasi tidak memerlukan proses build atau server Node.js untuk menampilkan halaman.

## Urutan penggunaan

Jika proyek belum pernah disiapkan pada instalasi ini, mulai dari **Persiapan awal**. Setelah persiapan selesai, langsung ikuti **Menjalankan aplikasi** setiap kali ingin menggunakannya. Persiapan database, pembuatan application key, dan pembuatan akun staf tidak perlu diulang setiap kali menjalankan aplikasi.

Semua perintah dijalankan dari folder utama proyek, yaitu folder yang berisi `artisan` dan `composer.json`. Contoh lokasi proyek adalah `D:\Git\PBL`; sesuaikan dengan lokasi hasil clone atau unduhan Anda.

## Persiapan awal — sekali untuk setiap instalasi

1. Siapkan PHP 8.3+ beserta extension yang dibutuhkan Laravel, termasuk PDO MySQL, serta Composer dan MySQL 8.4. Pastikan perintah `php` dan `composer` tersedia di terminal.
2. Clone atau unduh repository, lalu buka PowerShell di folder utama proyek. Instal dependency:

   ```powershell
   composer install
   ```

3. Jika `.env` belum ada, salin file contohnya. Pertahankan `.env` yang sudah dikonfigurasi pada instalasi yang sudah berjalan.

   ```powershell
   Copy-Item .env.example .env
   ```

4. Jalankan server MySQL, lalu buat database baru khusus proyek dan siapkan akun MySQL yang dapat mengaksesnya melalui alat administrasi database yang Anda gunakan. Atur `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD` dalam `.env` sesuai konfigurasi tersebut. Nilai pada `.env.example` hanyalah contoh; port 3311 tidak wajib untuk instalasi baru. Jangan menggunakan database aplikasi lain.
5. Buat application key dan tabel aplikasi. MySQL harus tetap berjalan saat perintah ini dijalankan.

   ```powershell
   php artisan key:generate
   php artisan migrate
   ```

6. Buat akun staf untuk masuk ke dasbor dengan perintah berikut:

   ```powershell
   php artisan pbl:staff staff@example.test
   ```

   `staff@example.test` adalah **contoh alamat email untuk login**, bukan kata sandi. Ganti dengan alamat email yang ingin digunakan.

   **Kata sandi tidak ditulis dalam perintah.** Setelah perintah dijalankan, terminal meminta `Kata sandi baru (minimal 12 karakter)`. Ketik kata sandi pilihan Anda, lalu tekan Enter. Karakter yang diketik disembunyikan oleh terminal. Gunakan email dan kata sandi tersebut untuk masuk ke dasbor staf.

   Registrasi staf secara publik tidak tersedia. File login demo `storage/local/demo-credentials.txt` hanya ada pada instalasi demo yang sudah dikonfigurasi dan tidak disertakan dalam Git.

Setelah keenam langkah selesai, lanjutkan ke bagian berikutnya. Gunakan data buatan saat mencoba aplikasi.

## Menjalankan aplikasi — setiap kali digunakan

1. Pastikan server MySQL yang sesuai dengan `.env` sudah berjalan. Jika MySQL dijalankan sebagai layanan otomatis, cukup pastikan layanannya aktif.
2. Buka PowerShell di folder utama proyek, lalu jalankan server web:

   ```powershell
   php artisan serve --host=127.0.0.1 --port=8085 --no-reload --quiet
   ```

3. Biarkan terminal tersebut terbuka. Buka [halaman pelanggan](http://127.0.0.1:8085/) atau [dasbor staf](http://127.0.0.1:8085/staf). Untuk mengakses dasbor staf, masuk menggunakan akun yang dibuat saat persiapan awal.

### Pintasan untuk instalasi dengan konfigurasi lokal

Jika instalasi **sudah memiliki** `storage/local/runtime.json` dengan lokasi executable yang benar dan database MySQL proyek yang sudah diinisialisasi di `storage/local/mysql`, perintah berikut dapat menggantikan langkah menjalankan MySQL dan server web di atas:

```powershell
.\scripts\start.ps1
```

Konfigurasi lokal ini tidak disertakan dalam Git dan tidak dibuat oleh `composer install` atau `php artisan migrate`. Pada konfigurasi tersebut, skrip memakai MySQL khusus proyek pada port 3311, sehingga koneksi `.env` juga harus sesuai. Skrip tidak menginisialisasi database atau membuat akun MySQL baru. Tanpa `runtime.json`, skrip hanya menjalankan server web menggunakan `php` dari terminal; MySQL tetap perlu dijalankan sendiri.

## Menghentikan aplikasi

Tekan **Ctrl+C** pada terminal server web. Jika MySQL khusus proyek dijalankan melalui `scripts/start.ps1`, hentikan juga melalui:

```powershell
.\scripts\stop-database.ps1
```

Jika MySQL dikelola melalui layanan atau alat lain, kelola penghentiannya melalui cara tersebut dengan memperhatikan aplikasi lain yang mungkin memakai server yang sama.

## Memperbarui aplikasi

Bagian ini berlaku saat memasang pembaruan pada instalasi yang sudah disiapkan. Pertahankan `.env`, application key, akun staf, dan data yang sudah ada; jangan mengulang seluruh persiapan awal.

Cadangkan database sebelum menerapkan perubahan schema. Setelah memperbarui kode, jalankan `composer install` bila dependency berubah dan `php artisan migrate` bila pembaruan menambahkan migration. Pastikan MySQL aktif saat menjalankan migration.

Untuk pembaruan dari versi satu antrean, migration `2026_11_17_000001_add_queue_types` menambahkan jenis layanan ke tiket dan riwayat. Data antrean meja sebelumnya masuk Makan di Tempat; nomor, tautan privat, status, waktu, dan riwayatnya dipertahankan. Rollback memerlukan penghentian sementara seluruh penulisan; migration menolak rollback apabila tiket atau riwayat Bawa Pulang masih ada agar klasifikasi layanan tidak hilang.

Pembaruan pilihan pelanggan memakai migration `2026_11_18_000001_add_customer_queue_options`. Setelah backup dan penghentian sementara seluruh penulisan, jalankan `php artisan migrate` sebelum menggunakan kode baru. Migration menambahkan urutan antrean terpisah dan hubungan tiket pengganti tanpa mengubah nomor, status, waktu, hash akses atau riwayat lama. Rollback ditolak jika beri giliran/perpindahan layanan sudah digunakan karena urutan dan hubungan riwayat harus dipertahankan.

Migration `2026_11_18_000002_add_auto_call_settings` menambahkan pengaturan panggilan otomatis untuk kedua layanan. Setelah migration, pengaturan awal keduanya **Nonaktif**. Pemberitahuan pembatalan memakai riwayat yang tersedia dan dapat tampil sebelum migration pengaturan ini.

Migration `2026_11_25_000001_add_service_estimate_seeds` menambahkan nilai awal estimasi per layanan (`dine_in_seed_minutes` dan `takeaway_seed_minutes`, keduanya default kosong/`null`) untuk digunakan saat tiket selesai dalam 60 menit terakhir masih kurang dari 3.

Migration `2026_11_27_000001_add_active_ticket_quotas` menambahkan kuota tiket aktif yang terpisah untuk kedua layanan. Setelan awal kosong, sehingga staf dapat memilih kuota sesuai kondisi restoran.

Migration `2026_11_27_000002_add_restaurant_operations` menambahkan status operasional, jam pendaftaran, dan batas ETA. Instalasi yang sudah berjalan tetap Berjalan dengan jam dan batas baru kosong sampai staf mengaturnya.

Migration `2026_11_30_000001_add_service_ticket_numbering` memisahkan counter nomor tiket per layanan (`next_dine_in_number` untuk `M-…` dan `next_takeaway_number` untuk `B-…`) serta mengganti indeks unik `number` menjadi komposit `(queue_type, number)` sambil mempertahankan `next_number` sebagai urutan `queue_order` yang monoton. Rollback ditolak apabila kedua layanan sudah memiliki angka tiket yang sama.

Migration `2026_11_30_000002_add_takeaway_processing_capacity` menambahkan batas kapasitas pemrosesan bersamaan Bawa Pulang (`takeaway_processing_capacity`, default kosong/`null`) untuk membatasi jumlah tiket Bawa Pulang berstatus Dipanggil dan Hadir secara serentak.

Migration `2026_11_30_000003_add_operation_reasons` menambahkan `operation_reason` dan `operation_note` pada `queue_settings` untuk menyimpan alasan jeda/penutupan operasional beserta catatan opsional staf.

## Verifikasi

Bagian ini untuk pengembangan dan pengujian, bukan langkah wajib setiap kali menjalankan aplikasi. Siapkan database pengujian terpisah, salin konfigurasi `.env` menjadi `.env.testing`, lalu sesuaikan `APP_ENV=testing`, `DB_DATABASE`, dan kredensialnya. Nama database pengujian harus berakhiran `_testing`. Pengujian menggunakan `RefreshDatabase`; jangan mengarahkannya ke database operasional.

```powershell
php artisan test --compact
php tests/Support/concurrency.php
node --check public/app.js
```

Pengembangan, pengujian otomatis, dan pemeriksaan akses serentak menggunakan database terpisah. Nama yang digunakan pada konfigurasi demo adalah `pbl`, `pbl_testing`, dan `pbl_concurrency`. Skrip concurrency **menghapus dan membuat ulang tabel hanya di dalam `pbl_concurrency`**, yang harus disiapkan khusus untuk data pengujian yang boleh dihapus. Suite pengujian utama menggunakan koneksi dalam `.env.testing`. Node.js hanya diperlukan untuk pemeriksaan sintaks JavaScript di atas, bukan untuk menjalankan aplikasi.

Hasil pemeriksaan dan batas verifikasinya dicatat dalam [docs/verification.md](docs/verification.md).

## Alur dan aturan antrean

Jenis layanan, nama pelanggan, dan jumlah orang wajib diisi; nomor telepon bersifat opsional. Halaman pelanggan mendukung antarmuka dwibahasa (**Indonesia / Inggris**, F9) melalui pemilih bahasa di header (`POST /bahasa`) sambil menjaga halaman staf tetap berbahasa Indonesia. Pada formulir pelanggan, jumlah orang dibatasi 1 sampai 10 (rombongan lebih dari 10 orang diminta menghubungi staf); staf tetap dapat mendaftarkan rombongan lebih dari 10 orang melalui halaman tambah antrean staf. Pelanggan menyimpan tautan pribadi menuju tiket antreannya. Halaman tiket hanya menghitung posisi, perkiraan, dan panggilan pada layanan tiket tersebut. Staf memilih tab layanan, lalu memanggil menurut urutan antrean saat ini: urutan masuk, dengan penyesuaian jika pelanggan memberi giliran. Panggilan pada satu antrean tidak memajukan antrean lainnya.

Kedua layanan mempertahankan tahap Menunggu → Dipanggil → Hadir → Selesai. Staf mengonfirmasi kedatangan sebelum menyelesaikan tiket. Pada Makan di Tempat, selesai berarti sudah diarahkan ke meja; Bawa Pulang menampilkan konfirmasi penyelesaian layanan oleh staf tanpa menambah tahap pemesanan/penyiapan baru. Beberapa pelanggan tetap dapat dipanggil dan menunggu kedatangan secara bersamaan.

Sebelum memanggil, staf melihat nomor dan jumlah orang pada rombongan berikutnya. Untuk Makan di Tempat, periksa apakah ada meja yang muat. Jika rombongan berikutnya berubah sebelum klik diproses, dasbor meminta staf memeriksa kembali nomor dan jumlah orang.

Untuk membatasi pendaftaran, pilih tab layanan dan buka **Kuota pendaftaran**. Kuota menghitung tiket Menunggu, Dipanggil, dan Hadir. Staf juga dapat memasang batas perkiraan tunggu per layanan. Kosongkan setiap nilai untuk melepas batas tersebut. Saat kuota tercapai atau perkiraan tunggu melebihi batas, layanan tampil **Penuh**. Tiket yang sudah terdaftar tetap dapat diproses.

Atur jam buka pendaftaran, jam tutup, dan batas 30–60 menit sebelum tutup pada pengaturan operasional. Jam berlaku setiap hari dalam WITA. Setelah batas, staf masih dapat melayani tiket yang ada. Dari panel operasional, **Jeda** memerlukan alasan jeda (ditambah catatan opsional), menahan panggilan, membekukan waktu hadir sambil menyimpan tiket, dan menampilkan alasannya kepada pelanggan. **Tutup** memerlukan alasan penutupan (ditambah catatan opsional) dan membatalkan tiket Menunggu dan Dipanggil dengan riwayat, sementara tiket Hadir dapat diselesaikan. Gunakan **Buka kembali** untuk menghapus alasan operasional dan menerima pendaftaran baru sesuai jam dan batas aktif. Saat layanan berstatus **Penuh** karena kuota atau batas ETA, halaman pendaftaran menampilkan perkiraan buka kembali (rentang 5 menit + perkiraan jam WITA) berdasarkan laju layanan EWMA/nilai awal bila tersedia, atau pemberitahuan apabila melewati batas tutup harian.

Nomor memakai urutan independen per layanan tanpa reset tengah malam: `M-001, M-002, …` untuk Makan di Tempat dan `B-001, B-002, …` untuk Bawa Pulang. Pencarian pada dasbor staf mendukung prefiks layanan aktif (`M-…` atau `B-…`) maupun angka tanpa prefiks, tanpa mencocokkan prefiks layanan lain. Estimasi waktu tunggu dihitung dinamis per layanan dari selang antar-panggilan hingga 10 tiket selesai terakhir dalam 60 menit (berbobot jumlah orang di depan untuk Makan di Tempat, per tiket untuk Bawa Pulang) dan ditampilkan dalam rentang kelipatan 5 menit. Jika kurang dari 3 tiket selesai, sistem memakai nilai awal per layanan bila sudah diatur staf.

Pembatalan atau tindakan melewati antrean mengakhiri tiket. Pelanggan yang kembali harus mengambil nomor baru.

Jika pelanggan membatalkan tiketnya setelah dipanggil, dasbor staf menampilkan pemberitahuan terbaru dari kedua layanan, termasuk nomor tiket, layanan dan waktu pembatalan. Untuk mengaktifkan **Panggilan otomatis**, pilih tab layanan, buka pengaturannya, pilih **Aktif**, lalu simpan. Sistem akan memanggil satu tiket berikutnya yang sedang menunggu di layanan tersebut dan mencantumkan nomornya pada pemberitahuan. Jika antrean kosong saat pembatalan, staf tetap memanggil pendaftar berikutnya secara manual.

Pada **Ubah atau batalkan antrean**, pelanggan dapat tetap menunggu, pindah layanan, memberi giliran atau membatalkan dengan alasan. Pindah/beri giliran hanya tersedia saat Menunggu; pembatalan juga tersedia saat Dipanggil. Pindah layanan menutup nomor lama dan membuat nomor baru di akhir antrean tujuan; simpan tautan tiket baru. Beri giliran memundurkan posisi di belakang hingga tiga pelanggan yang masih menunggu dalam layanan yang sama, tanpa mengganti nomor. Jika kurang dari tiga, pindah ke akhir; jika tidak ada, posisi tidak berubah. Tindakan ini dapat dikonfirmasi lagi, sedangkan pengiriman ulang permintaan yang sama tidak memindahkan dua kali.

Batas hadir awal adalah 15 menit untuk Makan di Tempat dan 10 menit untuk Bawa Pulang. Saat waktu habis, staf dapat mengonfirmasi kedatangan, memilih **Lewati**, atau memberikan satu kali **Perpanjang 15 menit**. Pelanggan yang dilewati perlu mengambil nomor baru. Untuk permintaan seperti pelanggan kehilangan tautan, staf tetap dapat memilih **Batalkan** dengan alasan. Batas hadir dan akurasi estimasi masih perlu divalidasi bersama pihak restoran.

Melalui menu **Ringkasan per jam** (`GET /staf/ringkasan`, F11), staf terautentikasi dapat melihat distribusi jumlah antrean per jam (WITA) menurut tanggal dan jenis layanan, lengkap dengan jam tersibuk, rincian status, opsi tampilan semua 24 jam, dan tanpa menampilkan data pribadi pelanggan (nama, telepon, atau hash token).

## Dokumentasi dan keamanan

Lihat [spesifikasi](docs/specification.md), [rancangan sistem](docs/design.md), dan [catatan verifikasi](docs/verification.md). Panduan kanonis dan sumber akademik berada di `Z:\Projects\Project Based Learning` (`\\TRUENAS\Vault\Projects\Project Based Learning`); baca `AGENTS.md`, `INDEX.md`, dan `DECISIONS.md` di sana. Seluruh presentasi bersifat historis dan tidak menjadi sumber otoritatif saat ini. Proposal revisi 29 halaman telah diindeks sebagai sumber tersedia, tetapi tidak menyetujui seluruh aturan usulannya. Direktori `reference/` yang dipensiunkan bukan baseline sumber saat ini.

Presentasi pada 3 November 2026 merupakan PBL Tahap 1 yang berfokus pada perancangan. Aplikasi yang sudah berjalan tidak berarti seluruh deliverable penilaian atau validasi bersama pihak restoran telah selesai.

Tautan tiket merupakan rahasia akses. Jangan membagikan tangkapan layar URL atau log yang memuat tautan tersebut. Saat mengonfigurasi Nginx, gunakan `public` sebagai document root, nonaktifkan access log untuk rute `/tiket/`, aktifkan HTTPS, dan cegah akses ke `.env`, `storage`, serta root proyek.

Konfigurasi produksi dan kebijakan retensi data belum termasuk dalam demo lokal ini. Aplikasi tidak mencakup notifikasi SMS/WhatsApp, akun pelanggan, pembayaran, pemesanan menu, atau pemantauan ketersediaan meja secara otomatis.
