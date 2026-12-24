# Antrean Digital

Prototipe Project Based Learning (PBL) untuk mengelola dua antrean independen pada satu restoran di Kuta (**Makan di Tempat** `M-…` dan **Bawa Pulang** `B-…`). Dibangun dengan Laravel 13, PHP 8.3+, MySQL/MariaDB (atau SQLite untuk pengembangan lokal), Blade, CSS, dan JavaScript biasa tanpa proses build Node.js.

## Prasyarat & persiapan awal

Lakukan langkah berikut **sekali** pada instalasi baru dari direktori utama proyek (tempat `artisan` dan `composer.json` berada):

1. Siapkan PHP 8.3+ (beserta ekstensi PDO MySQL/SQLite), Composer, dan server MySQL/MariaDB (atau SQLite).
2. Instal dependency dan siapkan `.env` (pertahankan `.env` jika instalasi sudah pernah dikonfigurasi):

   ```bash
   composer install
   cp .env.example .env
   ```

3. Atur koneksi database pada `.env` (`DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). Gunakan database khusus proyek; nilai pada `.env.example` hanya contoh.
4. Buat application key dan jalankan migration:

   ```bash
   php artisan key:generate
   php artisan migrate
   ```

5. Buat akun staf (registrasi staf publik tidak tersedia; kata sandi diminta tersembunyi minimal 12 karakter, jangan ditulis di perintah):

   ```bash
   php artisan pbl:staff staff@example.test
   ```

## Menjalankan & menghentikan aplikasi

1. Pastikan server database yang sesuai dengan `.env` aktif.
2. Jalankan server web lokal (`--quiet` mencegah tautan `/tiket/` tercetak ke log terminal):

   ```bash
   php artisan serve --host=127.0.0.1 --port=8085 --no-reload --quiet
   ```

3. Buka [halaman pelanggan](http://127.0.0.1:8085/) atau [dasbor staf](http://127.0.0.1:8085/staf). Gunakan `--host=0.0.0.0` bila ingin mengakses dari ponsel pada LAN yang sama.
4. Hentikan server web dengan **Ctrl+C**.

Pada instalasi Windows lokal yang sudah memiliki `storage/local/runtime.json` dan MySQL khusus proyek di `storage/local/mysql`, pintasan `.\scripts\start.ps1` dan `.\scripts\stop-database.ps1` juga tersedia.

## Data demo sintetis

Untuk menyiapkan data antrean sintetis yang langsung mengaktifkan estimasi dinamis EWMA, ringkasan per jam (WITA), antrean aktif, dan pemberitahuan pembatalan staf sebelum presentasi:

```bash
php artisan pbl:demo-seed --fresh --save-links
```

- `--fresh` menghapus tiket dan riwayat antrean lama tanpa mengubah akun staf (`users`).
- `--save-links` (opsional) menyimpan tautan tiket demo aktif secara privat ke `storage/local/demo-links.txt` (diabaikan Git); token tidak dicetak ke stdout.
- Perintah ini diblokir pada lingkungan `production`.

## Memperbarui aplikasi

Cadangkan database sebelum menerapkan pembaruan. Pertahankan `.env`, application key, akun staf, dan data yang ada, lalu jalankan `composer install` (bila dependency berubah) dan `php artisan migrate` (bila ada migration baru). Catatan kompatibilitas dan rollback tiap migration terdokumentasi di [docs/design.md](docs/design.md).

## Verifikasi & pengujian

Pengujian memakai `RefreshDatabase`; jangan mengarahkannya ke database operasional. Pastikan `.env.testing` memakai database berakhiran `_testing` (atau jalankan dengan SQLite `:memory:`). Skrip concurrency menghapus dan membuat ulang tabel khusus di database disposable `pbl_concurrency`.

```bash
DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= php artisan test --compact
php artisan test --compact                # memakai .env.testing (*_testing)
php tests/Support/concurrency.php         # memakai pbl_concurrency (MySQL/MariaDB)
node --check public/app.js                # cek sintaks JS (Node tidak wajib untuk menjalankan app)
```

## Dokumentasi & keamanan

- **Spesifikasi fitur & aturan antrean:** [docs/specification.md](docs/specification.md)
- **Arsitektur, class diagram, ERD & endpoint:** [docs/design.md](docs/design.md)
- **Riwayat verifikasi & batas pengujian:** [docs/verification.md](docs/verification.md)
- **Panduan kanonis & keputusan proyek:** `Z:\Projects\Project Based Learning` (`AGENTS.md`, `INDEX.md`, `DECISIONS.md`).

Tautan `/tiket/{token}` adalah rahasia akses; jangan menaruh URL tiket, kredensial, atau data pelanggan asli di Git, tangkapan layar, atau log. Prototipe lokal ini tidak mencakup SMS/WhatsApp, akun pelanggan, pembayaran, pemesanan menu, reservasi meja jauh hari, atau konfigurasi produksi.
