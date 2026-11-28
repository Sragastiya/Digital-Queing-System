# Rancangan sistem

## Arsitektur

Browser -> Laravel routes/controllers/FormRequest -> QueueService / WaitEstimateService -> Eloquent -> MySQL/InnoDB. Blade melakukan escaping; JavaScript mengelola pilihan layanan, stepper, dialog, polling, dan tampilan waktu. CSS/JS dilayani langsung dari public, tanpa build frontend atau SPA.

`QueueType` membedakan `dine_in` dan `takeaway`. Query FIFO, snapshot dan daftar staf selalu dibatasi jenis layanan. Nomor tetap global dan singleton settings tetap menjadi mutex singkat untuk nomor serta operation_id; pemisahan alur layanan tidak mengubah urutan penguncian tersebut. Form staf membawa konteks layanan dan controller menolak tindakan yang tidak cocok dengan jenis tiket tersimpan.

Pilihan pelanggan 18 November menambahkan `queue_order` terpisah dari nomor A yang tetap. Beri giliran merotasi slot urutan milik pemohon dan hingga tiga Waiting berikutnya; tidak ada penomoran ulang atau pengurutan pecahan. Pindah layanan membuat tiket baru di akhir antrean tujuan dan membatalkan tiket asal dalam transaksi yang sama. Event `switch_service.related_ticket_id` menjadi hubungan riwayat antara kedua tiket; event ini juga mencatat pembuatan tiket tujuan, tanpa event issue tambahan dengan operation_id lain.

StaffAuthController mengelola session login/logout. CustomerQueueController memverifikasi hash tautan akses. StaffQueueController memerlukan auth. QueueService mengunci singleton settings sebelum mengubah nomor atau status; event ditulis dalam transaksi yang sama. operation_id unik memungkinkan retry mengembalikan hasil yang sama, termasuk hasil call kosong.

## Class diagram

```mermaid
classDiagram
class QueueTicket {
 +QueueType queue_type
 +int number
 +int queue_order
 +string customer_name
 +int party_size
 +string phone
 +TicketStatus status
 +displayNumber() string
 +events()
}
class User {
 +string name
 +string email
}
class QueueSetting {
 +int next_number
 +int arrival_grace_minutes
 +int estimate_interval_minutes
 +float dine_in_seed_minutes
 +float takeaway_seed_minutes
 +int near_turn_threshold
}
class QueueEvent {
 +QueueType queue_type
 +string actor
 +string action
 +string operation_id
 +string reason
 +int related_ticket_id
}
class QueueService {
 +issue(data, token, operation, staff)
 +callNext(operation, staff, queueType)
 +transition(ticket, action, operation, staff, reason)
 +giveTurn(ticket, operation)
 +switchService(ticket, sourceToken, destination, operation)
}
class WaitEstimateService {
 +snapshot(queueType, ticket) array
 +formatRange(min, max, short) string
}
QueueTicket "0..1" --> "0..*" QueueEvent : records
QueueEvent "0..*" --> "0..1" QueueTicket : transferDestination
User "0..1" --> "0..*" QueueEvent : performs
QueueService --> QueueSetting : locks
QueueService --> QueueTicket : changes
QueueService --> QueueEvent : records
WaitEstimateService --> QueueTicket : countsWaiting
WaitEstimateService --> QueueSetting : readsInterval
```

## ERD dan migration

```mermaid
erDiagram
USERS o|--o{ QUEUE_EVENTS : performs
QUEUE_TICKETS o|--o{ QUEUE_EVENTS : records
USERS {
 bigint id PK
 varchar name
 varchar email UK
 varchar password
}
QUEUE_SETTINGS {
 bigint id PK
 bigint next_number
 int arrival_grace_minutes
 int estimate_interval_minutes "nullable, legacy"
 decimal dine_in_seed_minutes "nullable"
 decimal takeaway_seed_minutes "nullable"
 int near_turn_threshold
}
QUEUE_TICKETS {
 bigint id PK
 bigint number UK
 bigint queue_order
 varchar queue_type
 char access_token_hash UK
 varchar customer_name
 smallint party_size
 varchar phone "nullable"
 varchar status
 timestamp joined_at
 timestamp called_at "nullable"
 timestamp arrival_deadline "nullable"
 timestamp arrived_at "nullable"
 timestamp completed_at "nullable"
 timestamp cancelled_at "nullable"
 varchar cancellation_reason "nullable"
}
QUEUE_EVENTS {
 bigint id PK
 bigint queue_ticket_id FK "nullable for empty call"
 bigint related_ticket_id FK "nullable, transfer destination"
 bigint user_id FK "nullable for customer"
 varchar actor
 varchar action
 varchar queue_type
 varchar from_status "nullable"
 varchar to_status "nullable"
 varchar reason "nullable"
 uuid operation_id UK
 timestamp created_at
}
```

Migration adalah sumber tepat tipe, panjang, nullability dan constraint. Index (queue_type, status, queue_order, number) melayani urutan Waiting per layanan; unique number global tetap dipertahankan. Migration 17 November mengisi tiket/event lama dengan dine_in, termasuk event panggilan kosong. Migration 18 November mengisi queue_order dari number tanpa mengubah field domain lama, lalu menambahkan FK tujuan transfer. Slot urutan tidak diberi unique constraint karena rotasi bertahap terjadi di dalam transaksi dengan mutex bersama; seluruh penulis melalui QueueService. Rollback ditolak sebelum DDL jika tindakan beri giliran/transfer atau perubahan urutan sudah ada. Hentikan seluruh penulisan sebelum migration/rollback. Tidak ada Customer/Restaurant tambahan tanpa kebutuhan akun atau multi-restoran. Tabel cache/jobs/session bawaan Laravel tidak menjadi entity domain. Singleton settings dibuat oleh migration.

Lifecycle: Waiting → Called → Arrived → Completed. Waiting/Called dapat dibatalkan pelanggan dan staf dapat membatalkan tiket aktif dengan alasan yang diizinkan. Cancelled, Completed dan Skipped terminal. Staf dapat melewati atau memperpanjang tiket Called saat deadline habis, dan tetap dapat menerima kedatangan selama statusnya Called. ETA dihitung untuk Waiting dengan sampel Completed.

## UI dan endpoint

- `/`: registration; `/antrean` POST: issue.
- `/tiket/{token}`: private status; `/status` suffix: safe JSON; `/batalkan` POST: confirmed cancellation.
- Suffix `/pilihan` GET menyediakan pilihan tanpa JavaScript; `/ubah-layanan` POST menerima layanan tujuan; `/beri-giliran` POST menerima operation UUID. Token privat dan validasi status tetap wajib. `/batalkan` sekarang juga memerlukan alasan pelanggan yang valid.
- `/staf/masuk`: login; `/staf`: dashboard; `/staf/status`: authenticated fragment polling.
- `/antrean/status` GET mengirim jumlah tiket aktif, kuota, status dan alasan per layanan. Pendaftaran memutakhirkan status tanpa mengganti form. `/staf/pengaturan/kuota` POST mengatur kuota tiket dan batas ETA layanan.
- `/staf/operasional/status` POST mengatur mode Berjalan, Dijeda, atau Ditutup untuk seluruh restoran. Versi mode menolak pengiriman ulang formulir lama setelah mode berubah. `/staf/operasional/jam` POST menyimpan jam penerimaan harian WITA dan batas sebelum tutup. Keduanya memakai autentikasi dan CSRF.
- `/staf/pengaturan/panggilan-otomatis` POST menyimpan pilihan untuk layanan yang dipilih. Kedua flag di `queue_settings` default nonaktif. Polling dasbor mengirim riwayat pembatalan Called oleh pelanggan dalam fragmen terpisah agar pemberitahuan bisa muncul saat filter sedang diedit.
- Staff add/call/settings/transitions are authenticated POST routes with CSRF.

QueueService memakai pengurutan dan batas hadir yang sama untuk panggilan manual maupun otomatis. Mutex settings dan operation UUID pembatalan mencegah panggilan ulang akibat retry. Saat ada panggilan otomatis, relasi `related_ticket_id` pada event pembatalan menunjuk tiket yang dipanggil dan ada event `auto_call` dengan aktor `system`. Rollback kolom relasi ditolak jika masih menyimpan tautan riwayat tersebut.

Pratinjau staf dan pemanggilan memakai query Waiting dengan urutan `queue_order`, lalu `number`. Form mengikat nomor kandidat melalui ID tiket. Server memeriksa bahwa kandidat masih di urutan pertama sebelum mengubah status, di bawah kunci yang sama dengan pemanggilan biasa. Pemeriksaan kursi tetap dilakukan oleh staf.

QueueAdmissionService mengelompokkan Waiting, Called dan Arrived sebagai tiket aktif. QueueService memakai kunci singleton sebelum membuat tiket atau mengubah kuota. Pemutaran ulang UUID dilakukan sebelum pemeriksaan kuota. Pendaftaran pelanggan, penambahan staf, dan pindah layanan memakai jalur pembuatan tiket yang sama. Status pendaftaran dihitung saat dibaca, dengan prioritas mode restoran, jam, kuota tiket, lalu batas ETA sebelum pembulatan. Slot dan jam kembali tersedia tanpa job latar belakang.

Jeda menyimpan `paused_at` dan tampilan memakai waktu itu sebagai acuan. Transaksi melanjutkan layanan menggeser deadline Called yang belum berakhir saat jeda dimulai. Transaksi penutupan menyimpan satu event `close_cancel` untuk setiap Waiting/Called yang dibatalkan. Keduanya memakai kunci settings → tiket; hanya penyelesaian dan pembatalan yang diizinkan pada tiket yang sesuai saat layanan dijeda. Jadwal harian hanya menahan penerbitan tiket baru.

Figma join 5:37, waiting 5:81, dashboard 5:121, called 5:221, cancel 5:259, arrived 5:512. Reused visual tokens: ink #17324D, teal #087E8B, pale #E9F5F4, background #F5F8FA. Actual Figma icons are stored under public/design. Forms use semantic HTML, focus outlines, labelled controls, and native dialog confirmation. The dashboard supports several pending arrivals instead of one current-call slot.

Pemisahan dua antrean mengikuti halaman V2 `39:2`: selector `39:19`/`39:72`/`39:125`, status pelanggan `39:178`/`39:309`, serta dasbor staf `35:129`/`35:234`. Komponen pilihan layanan default/selected `39:13`/`39:16` menjadi acuan kartu radio. Jumlah/status ditampilkan dari database, bukan data contoh Figma. Beberapa pending arrival, metrik Hadir, nomor A global dan statistik selesai sejak awal tetap mengikuti perilaku aplikasi yang sudah ada.

Pilihan F12 memperluas dialog pembatalan V2 `39:301`/`39:432` dengan Tetap di antrean, rincian pindah layanan, beri giliran dan pembatalan beralasan. UI menggunakan token warna, tombol, details, select dan dialog native yang sudah dipakai aplikasi. Modal pilihan dan halaman fallback memakai partial Blade yang sama; konfirmasi tetap terpisah agar tindakan/akibatnya jelas. Polling ditunda saat pilihan/konfirmasi terbuka, termasuk respons fetch yang sudah berjalan. Update canvas V2 dan pemeriksaan visual/interaksi browser masih terhalang akses alat; ini rancangan aplikasi tambahan, bukan klaim kesesuaian dengan layout F12 Figma yang sudah terverifikasi.

## Proteksi dan pengecualian

No public staff registration. Customer token 256-bit, SHA-256 stored, no sequential-number lookup. Ticket pages use private/no-store and no-referrer. Public status JSON omits names and phone. Secrets are excluded from flashed input. Unique operations and lock ordering protect simultaneous actions. Overdue remains manual; empty queue, stale transitions, invalid links, reconnect failures and duplicate submissions have explicit handling.


## Deskripsi use case awal

| Use case | Aktor / prasyarat | Alur utama | Pengecualian / hasil |
| --- | --- | --- | --- |
| Ambil nomor | Pelanggan, halaman registrasi | Isi nama/jumlah orang, telepon opsional; kirim; sistem memberikan tiket | Isian tidak valid ditolak; retry tidak membuat tiket kedua |
| Pantau antrean | Pemegang tautan privat | Buka tiket; lihat posisi/status; polling memperbarui informasi | Link invalid 404; koneksi gagal menampilkan status stale |
| Batalkan sendiri | Pelanggan, Waiting/Called | Buka pilihan; pilih alasan; konfirmasi; nomor keluar dari antrean | Alasan wajib; Cancelled terminal; kembali harus ambil nomor baru |
| Pindah layanan | Pelanggan, Waiting | Konfirmasi tujuan/nomor baru; tiket asal ditutup dan tiket baru dibuat atomik | Tujuan harus berbeda; retry mengembalikan tautan pengganti yang sama; Called ditolak |
| Beri giliran | Pelanggan, Waiting | Konfirmasi; lewati hingga tiga Waiting berikutnya pada layanan yang sama | Jika sudah terakhir, penjelasan tanpa perubahan; nomor tetap, retry tidak memindahkan dua kali |
| Masuk/keluar | Staf dengan akun yang diprovisikan | Login, session baru; logout mengakhiri session | Kredensial salah ditolak; rate limit terpisah dari polling |
| Tambah pelanggan | Staf login | Isi form yang sama; sistem menambahkan di akhir FIFO | Validasi dan duplicate-submit sama dengan pelanggan |
| Panggil berikutnya | Staf login, tempat tersedia menurut staf | Sistem mengunci queue, mengambil Waiting paling awal, menyimpan Called dan deadline | Empty result aman untuk retry; Called sebelumnya tetap berlaku |
| Konfirmasi kedatangan | Staf, Called | Verifikasi orang di lokasi, ubah ke Arrived | Pelanggan terlambat dapat diterima selama tiket masih Called |
| Selesaikan | Staf, Arrived | Arahkan ke meja lalu tandai Completed | Tidak boleh langsung menyelesaikan Waiting/Called |
| Batalkan | Staf, tiket aktif | Pilih alasan, konfirmasi, simpan Cancelled | Permintaan pelanggan, gangguan layanan, atau alasan lain |
| Lewati atau perpanjang batas hadir | Staf, Called pada atau setelah deadline | `skip` mencatat no-show dan menutup tiket sebagai Skipped. `extend` menambah waktu 15 menit sejak keputusan staf dan mempertahankan Called | Kedua aksi memeriksa ulang deadline dengan kunci yang sama seperti check-in. Event `extend` membatasi satu perpanjangan per tiket, dan UUID mencegah eksekusi ulang |

## Activity flow

```mermaid
flowchart TD
    A([Mulai]) --> B[Buka tautan dan isi data]
    B --> C{Data valid?}
    C -->|Tidak| B
    C -->|Ya| D[Terbitkan tiket Waiting]
    D --> E[Pantau status]
    E --> F{Pelanggan batal?}
    F -->|Ya, dikonfirmasi| X[Cancelled]
    F -->|Tidak| G[Staf memanggil FIFO ketika tempat tersedia]
    G --> H[Called dan deadline per tiket]
    H --> I{Pelanggan tiba?}
    I -->|Ya| J[Staf konfirmasi Arrived]
    I -->|Belum| K{Batas hadir terlewati?}
    K -->|Tidak| I
    K -->|Ya| L{Staf membatalkan?}
    L -->|Ya| X
    L -->|Tidak| I
    J --> M[Arahkan ke meja]
    M --> N[Completed]
    X --> Z([Selesai])
    N --> Z
```

## Sequence panggilan dan pembaruan status

```mermaid
sequenceDiagram
    actor S as Staf
    participant C as StaffQueueController
    participant Q as QueueService
    participant DB as MySQL
    participant P as Halaman pelanggan
    participant CC as CustomerQueueController
    S->>C: POST call + CSRF + operation UUID
    C->>Q: callNext(operation, staff)
    Q->>DB: BEGIN, lock singleton
    alt Operation sudah diproses
        DB-->>Q: Event hasil sebelumnya
    else Operation baru
        Q->>DB: Lock Waiting paling awal
        Q->>DB: Simpan Called + deadline + event
    end
    Q->>DB: COMMIT
    Q-->>C: Tiket atau hasil kosong
    C-->>S: Dashboard terbaru
    P->>CC: Poll status dengan tautan privat
    CC->>DB: Verifikasi token hash, baca status dan posisi Waiting
    DB-->>CC: Data tiket dan antrean
    CC-->>P: Payload aman tanpa data pelanggan lain
```

Diagram awal ini perlu dipindahkan/ditinjau dalam format presentasi yang sesuai rubrik. Activity dan sequence tidak menggantikan diagram UML use-case formal. Interaksi Figma masih perlu dihubungkan untuk prototype klik.
