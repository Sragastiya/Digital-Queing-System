# Rancangan sistem

## Arsitektur

Browser -> Laravel routes/controllers/FormRequest (`SetCustomerLocale`, `JoinQueueRequest`) -> `QueueService` / `QueueAdmissionService` / `WaitEstimateService` / `HourlySummaryService` -> Eloquent -> MySQL/InnoDB. Blade melakukan escaping; JavaScript (`public/app.js`) mengelola pilihan layanan, stepper, dialog konfirmasi/pilihan, polling berkala, hitung mundur, dan pembaruan status pendaftaran. CSS/JS dilayani langsung dari `public/`, tanpa build frontend atau SPA.

`QueueType` membedakan `dine_in` (`Makan di Tempat`, prefiks `M`) dan `takeaway` (`Bawa Pulang`, prefiks `B`). Query FIFO, pratinjau panggilan, snapshot estimasi, kuota, dan daftar staf selalu dibatasi jenis layanan. Penomoran tiket bersifat independen per layanan (`next_dine_in_number` → `M-001, M-002, …`; `next_takeaway_number` → `B-001, B-002, …`), sementara `next_number` pada singleton `queue_settings` dipertahankan sebagai alokator `queue_order` yang monoton lintas layanan sekaligus mutex singkat untuk penulisan dan `operation_id`. Form staf membawa konteks layanan dan controller menolak tindakan yang tidak cocok dengan jenis tiket tersimpan.

Pilihan pelanggan (F12) memakai `queue_order` terpisah dari `number`. Beri giliran merotasi slot urutan milik pemohon dan hingga tiga tiket Waiting berikutnya dalam layanan yang sama tanpa mengubah nomor tiket. Pindah layanan membuat tiket baru di akhir antrean tujuan (dengan prefiks layanan tujuan) dan membatalkan tiket asal dalam transaksi yang sama; `queue_events.related_ticket_id` menghubungkan kedua tiket.

`SetCustomerLocale` menyediakan antarmuka dwibahasa Indonesia/Inggris (`id`/`en`) untuk seluruh halaman dan JSON pelanggan (`POST /bahasa` atau `?lang=`), sementara dasbor staf tetap berbahasa Indonesia. `JoinQueueRequest` membatasi `party_size` pelanggan pada `1–10` (mengarahkan rombongan > 10 menghubungi staf) dan tetap mengizinkan staf mendaftarkan hingga `65535` melalui `/staf/tambah`.

`StaffAuthController` mengelola session login/logout. `CustomerQueueController` memverifikasi hash SHA-256 tautan akses. `StaffQueueController` memerlukan autentikasi staf. `QueueService` mengunci singleton `queue_settings` (`lockForUpdate`) sebelum membuat tiket, memanggil, mengubah status, memperbarui kuota/kapasitas, atau mengubah mode operasional; event audit ditulis dalam transaksi yang sama. `operation_id` unik menjamin retry mengembalikan hasil yang sama, termasuk hasil panggilan kosong.

## Class diagram

```mermaid
classDiagram
class QueueType {
 <<enumeration>>
 DineIn
 Takeaway
 +label() string
 +prefix() string
}
class TicketStatus {
 <<enumeration>>
 Waiting
 Called
 Arrived
 Completed
 Skipped
 Cancelled
 +label() string
 +isTerminal() bool
}
class QueueOperationMode {
 <<enumeration>>
 Open
 Paused
 Closed
 +label() string
}
class QueueOperationReason {
 <<enumeration>>
 KitchenPrep
 ShortDisruption
 StaffBreak
 ClosingTime
 SoldOut
 MajorDisruption
 Other
 +forMode(mode) array
 +allowedFor(mode) bool
 +label() string
}
class QueueTicket {
 +QueueType queue_type
 +int number
 +int queue_order
 +string customer_name
 +int party_size
 +string phone
 +TicketStatus status
 +displayNumber() string
 +waitingInCallOrder(queueType) Builder
 +events() HasMany
 +deadlineExtensions() HasMany
 +arrivalWindowExpired(asOf) bool
}
class User {
 +string name
 +string email
}
class QueueSetting {
 +int next_number
 +int next_dine_in_number
 +int next_takeaway_number
 +int arrival_grace_minutes
 +int estimate_interval_minutes
 +float dine_in_seed_minutes
 +float takeaway_seed_minutes
 +int near_turn_threshold
 +bool auto_call_dine_in
 +bool auto_call_takeaway
 +int dine_in_active_ticket_quota
 +int takeaway_active_ticket_quota
 +int takeaway_processing_capacity
 +QueueOperationMode operation_mode
 +int operations_version
 +datetime paused_at
 +string operation_reason
 +string operation_note
 +string registration_opens_at
 +string restaurant_closes_at
 +int registration_cutoff_minutes
 +int dine_in_max_eta_minutes
 +int takeaway_max_eta_minutes
 +scheduledAdmissionStatus(at) string
 +arrivalGraceMinutesFor(queueType) int
 +nextNumberFor(queueType) int
 +takeawayProcessingCapacity() int
 +operationReason() QueueOperationReason
 +operationNote() string
}
class QueueEvent {
 +QueueType queue_type
 +string actor
 +string action
 +string from_status
 +string to_status
 +string operation_id
 +string reason
 +int related_ticket_id
}
class QueueService {
 +issue(data, token, operation, staff) QueueTicket
 +callNext(operation, staff, queueType, expectedTicketId) QueueTicket
 +transition(ticket, action, operation, staff, reason) QueueTicket
 +giveTurn(ticket, operation) QueueTicket
 +switchService(ticket, sourceToken, destination, operation) array
 +updateActiveTicketQuota(queueType, quota, etaSetting) void
 +updateTakeawayProcessingCapacity(capacity) void
 +takeawayProcessingCount() int
 +takeawayCapacityState(settings) array
 +changeOperationMode(mode, version, staff, reason, note) void
 +updateOperatingHours(opening, closing, cutoff) void
}
class QueueAdmissionService {
 +status(settings, type) array
 +statuses() array
 +requireSpace(settings, type) void
}
class WaitEstimateService {
 +snapshot(queueType, ticket, settings) array
 +projectedMinutesForNextApplicant(queueType, settings) float
 +reopenEstimate(queueType, settings, status, activeCount) array
 +formatRange(min, max, short) string
}
class HourlySummaryService {
 +forDate(witaDate, queueType, includeEmptyHours) array
}
QueueTicket "0..1" --> "0..*" QueueEvent : records
QueueEvent "0..*" --> "0..1" QueueTicket : relatedTicket
User "0..1" --> "0..*" QueueEvent : performs
QueueTicket --> QueueType
QueueTicket --> TicketStatus
QueueSetting --> QueueOperationMode
QueueSetting ..> QueueOperationReason
QueueService --> QueueSetting : locks
QueueService --> QueueTicket : manages
QueueService --> QueueEvent : records
QueueService --> QueueAdmissionService : checksSpace
QueueAdmissionService --> WaitEstimateService : computesEtaAndReopen
WaitEstimateService --> QueueTicket : samplesAndCounts
WaitEstimateService --> QueueSetting : readsConfig
HourlySummaryService --> QueueTicket : aggregatesByWitaHour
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
 bigint next_dine_in_number
 bigint next_takeaway_number
 int arrival_grace_minutes
 int estimate_interval_minutes "nullable, legacy"
 decimal dine_in_seed_minutes "nullable"
 decimal takeaway_seed_minutes "nullable"
 int near_turn_threshold
 boolean auto_call_dine_in
 boolean auto_call_takeaway
 int dine_in_active_ticket_quota "nullable"
 int takeaway_active_ticket_quota "nullable"
 int takeaway_processing_capacity "nullable"
 varchar operation_mode
 bigint operations_version
 timestamp paused_at "nullable"
 varchar operation_reason "nullable"
 varchar operation_note "nullable"
 varchar registration_opens_at "nullable"
 varchar restaurant_closes_at "nullable"
 smallint registration_cutoff_minutes "nullable"
 smallint dine_in_max_eta_minutes "nullable"
 smallint takeaway_max_eta_minutes "nullable"
}
QUEUE_TICKETS {
 bigint id PK
 varchar queue_type "UK with number"
 bigint number "UK with queue_type"
 bigint queue_order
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
 bigint related_ticket_id FK "nullable, transfer or auto-call"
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

Migration adalah sumber tepat tipe, panjang, nullability dan constraint (10 migration domain dari `2026_11_01_000001_create_queue_tables` hingga `2026_11_30_000003_add_operation_reasons`):

- Index `(queue_type, status, queue_order, number)` melayani urutan Waiting per layanan; constraint unik komposit `(queue_type, number)` menggantikan unique global `number` mulai `2026_11_30_000001_add_service_ticket_numbering` agar `M-001` dan `B-001` berjalan independen.
- `queue_settings.next_number` tetap dipertahankan sebagai counter urutan `queue_order` yang monoton lintas layanan, sedangkan `next_dine_in_number` dan `next_takeaway_number` menyimpan counter nomor per layanan.
- Slot `queue_order` tidak diberi unique constraint karena rotasi bertahap terjadi dalam transaksi dengan mutex bersama; seluruh penulis melalui `QueueService`.
- Rollback migration sensitif (`add_queue_types`, `add_customer_queue_options`, `add_restaurant_operations`, `add_service_ticket_numbering`) menolak eksekusi sebelum DDL apabila data yang bergantung pada schema baru sudah ada. Hentikan seluruh penulisan sebelum migration/rollback.
- Tidak ada tabel Customer/Restaurant terpisah tanpa kebutuhan akun pelanggan atau multi-restoran. Tabel `cache`/`jobs`/`sessions` bawaan Laravel tidak menjadi entity domain. Singleton `queue_settings` (`id = 1`) dibuat oleh migration awal.

Lifecycle: `Waiting → Called → Arrived → Completed`. Waiting/Called dapat dibatalkan pelanggan dengan alasan wajib, dan staf dapat membatalkan tiket aktif dengan alasan yang diizinkan. `Completed`, `Skipped`, dan `Cancelled` bersifat terminal. Staf dapat melewati (`skip` → `Skipped`) atau memperpanjang satu kali (`extend` +15 menit) tiket `Called` pada atau setelah deadline habis, serta tetap dapat mengonfirmasi kedatangan selama statusnya `Called`. Estimasi dinamis EWMA (`WaitEstimateService`) dihitung dari hingga 10 tiket `Completed` dalam 60 menit terakhir per layanan, dengan fallback nilai awal opsional per layanan bila sampel kurang dari 3.

## UI dan endpoint

- `/`: halaman pendaftaran pelanggan (`customer.join`); `POST /bahasa`: ganti bahasa pelanggan (`id`/`en`); `POST /antrean`: terbitkan tiket (batas `1–10` orang untuk pelanggan).
- `GET /antrean/status`: JSON status pendaftaran per layanan (jumlah aktif, kuota, status Buka/Penuh/Dijeda/Tutup, alasan/catatan operasional saat Dijeda/Tutup, serta `reopen_estimate` saat Penuh). Halaman pendaftaran memperbarui status berkala tanpa menghapus isian pelanggan.
- `/tiket/{token}`: status tiket privat; `/tiket/{token}/status`: JSON aman tanpa nama/telepon/hash (memuat status, posisi, estimasi, `operation_mode`, `operation_reason`, `operation_note`, `paused_at`, `deadline`); `POST /tiket/{token}/batalkan`: pembatalan pelanggan dengan alasan wajib.
- `GET /tiket/{token}/pilihan`: halaman pilihan pelanggan tanpa JavaScript; `POST /tiket/{token}/ubah-layanan`: pindah layanan (Waiting-only, membuat nomor tujuan baru); `POST /tiket/{token}/beri-giliran`: mundur hingga 3 posisi dalam layanan yang sama (Waiting-only).
- `/staf/masuk`: login staf; `/staf`: dasbor staf dua tab (`Makan di Tempat` dan `Bawa Pulang`) dengan pencarian sadar-prefiks (`M-…`, `B-…`, atau angka); `GET /staf/status`: polling fragmen papan, pemberitahuan pembatalan, dan `takeaway_capacity`; `GET /staf/ringkasan`: ringkasan jumlah antrean per jam WITA (F11, mendukung HTML/JSON, filter `tanggal`, `queue_type`, dan `semua_jam`).
- `GET/POST /staf/tambah`: penambahan pelanggan manual oleh staf (mengizinkan rombongan > 10 orang hingga batas penyimpanan `65535`).
- `POST /staf/panggil`: panggil tiket berikutnya per layanan sesuai FIFO, pratinjau kandidat (`expected_ticket_id`), dan batas kapasitas pemrosesan Bawa Pulang.
- `POST /staf/tiket/{ticket}/{action}` (`arrive`, `complete`, `cancel`, `skip`, `extend`): transisi tiket terautentikasi dengan CSRF dan `operation_id`.
- `POST /staf/pengaturan`: nilai awal estimasi tunggu per layanan (`dine_in_seed_minutes`, `takeaway_seed_minutes`).
- `POST /staf/pengaturan/panggilan-otomatis`: aktif/nonaktif panggilan otomatis per layanan setelah pembatalan pelanggan berstatus `Called` (default nonaktif).
- `POST /staf/pengaturan/kuota`: kuota tiket aktif (`Waiting + Called + Arrived`) dan batas perkiraan tunggu (`max_eta_minutes`) per layanan.
- `POST /staf/pengaturan/kapasitas`: batas kapasitas pemrosesan bersamaan Bawa Pulang (`takeaway_processing_capacity`, default kosong/`null`, menghitung `Called + Arrived`).
- `POST /staf/operasional/status`: mengubah mode `open`, `paused`, atau `closed` seluruh restoran dengan guard `operations_version`, alasan preset wajib (`QueueOperationReason`) saat Jeda/Tutup, dan catatan opsional (`max 160` karakter); alasan dan catatan otomatis dihapus saat kembali `open`.
- `POST /staf/operasional/jam`: jadwal jam buka/tutup pendaftaran harian WITA dan batas `30–60` menit sebelum tutup.

`QueueService` memakai pengurutan, batas hadir (`15` menit Makan di Tempat, `10` menit Bawa Pulang), dan guard kapasitas Bawa Pulang yang sama untuk panggilan manual maupun panggilan otomatis `D05`. Mutex `queue_settings` dan `operation_id` pembatalan mencegah panggilan ganda akibat retry. Saat ada panggilan otomatis, `related_ticket_id` pada event pembatalan menunjuk tiket yang dipanggil dan dicatat event `auto_call` dengan aktor `system`.

Pratinjau staf dan pemanggilan memakai query Waiting dengan urutan `queue_order`, lalu `number`. Form mengikat kandidat melalui `expected_ticket_id`. Server memeriksa bahwa kandidat masih di urutan pertama sebelum mengubah status, di bawah kunci yang sama dengan pemanggilan biasa. Pemeriksaan kecocokan meja Makan di Tempat tetap dilakukan staf dengan FIFO ketat (D09).

`QueueAdmissionService` mengelompokkan `Waiting`, `Called`, dan `Arrived` sebagai tiket aktif. `QueueService` mengunci singleton sebelum membuat tiket atau mengubah kuota. Replay `operation_id` diperiksa sebelum kuota. Pendaftaran pelanggan, penambahan staf, dan pindah layanan memakai jalur pembuatan tiket yang sama. Status pendaftaran dihitung saat dibaca dengan prioritas: mode operasional restoran (`paused`/`closed`), jadwal jam harian (`outside_hours`/`closing_soon`), kuota tiket (`full`), lalu batas ETA sebelum pembulatan (`eta_limit`). Saat `full` atau `eta_limit`, `WaitEstimateService::reopenEstimate()` menghitung perkiraan buka kembali dalam rentang kelipatan 5 menit + perkiraan jam WITA (atau `past_cutoff` jika melampaui batas tutup harian, atau belum dapat diperkirakan jika belum ada laju/nilai awal).

Jeda menyimpan `paused_at`, `operation_reason`, dan `operation_note` opsional; tampilan memakai `paused_at` sebagai acuan pembekuan hitung mundur. Melanjutkan layanan menggeser `arrival_deadline` tiket `Called` yang belum berakhir sebesar durasi jeda dan menghapus alasan/catatan jeda. Penutupan membatalkan seluruh `Waiting`/`Called` dengan event `close_cancel` per tiket (`reason = restaurant_closed`) sambil membiarkan tiket `Arrived` diselesaikan. Jadwal harian hanya menahan penerbitan tiket baru tanpa membatalkan tiket yang sudah ada.

Referensi visual Figma: layar awal 5:37, 5:81, 5:121, 5:221, 5:259, 5:512; halaman V2 `39:2` (`39:19`/`39:72`/`39:125`, `39:178`/`39:309`, `35:129`/`35:234`, `39:13`/`39:16`, dialog `39:301`/`39:432`). Token warna aktif pada `public/app.css` (sejak tema `255053a` dan pembaruan UI staf `4029290`: sidebar dapat dilipat, tab pengaturan, dialog konfirmasi keluar, login terpusat): navy `#0f172a`, cyan `#0ea5e9`, coral `#f97316`, ink `#1e293b`, background `#f8fafc` (menggantikan palet teal awal `#17324D`/`#087E8B`/`#E9F5F4`/`#F5F8FA` pada Figma awal); ikon tersimpan di `public/design/`. Konvensi nomor `M-…`/`B-…` telah diaktifkan menggantikan nomor global `A-…` pada 30 November 2026 (D10). Pembaruan kanvas Figma V2 untuk F12/F6/F10/F11/F13 dan tema terbaru masih terpisah dari implementasi aplikasi.

## Proteksi dan pengecualian

Tidak ada registrasi staf publik. Token pelanggan 256-bit, hanya hash SHA-256 yang disimpan, tanpa pencarian berurutan. Halaman tiket memakai `Cache-Control: no-store, private` dan `Referrer-Policy: no-referrer`. JSON status publik tidak memuat nama, nomor telepon, atau hash token. Rahasia dikecualikan dari flashed input. `operation_id` unik dan urutan kunci `queue_settings → queue_tickets` melindungi aksi serentak. Overdue tetap manual; antrean kosong, kandidat panggilan stale, transisi tidak sah, tautan tidak valid, gagal koneksi, dan pengiriman ganda ditangani eksplisit. Catatan tambahan operasional di-escape otomatis oleh Blade dan `textContent` di JavaScript.

## Deskripsi use case

| Use case | Aktor / prasyarat | Alur utama | Pengecualian / hasil |
| --- | --- | --- | --- |
| Ambil nomor (F1, F2) | Pelanggan, halaman registrasi (`/`), bahasa ID/EN (F9) | Pilih Makan di Tempat atau Bawa Pulang, isi nama, jumlah orang (`1–10`), telepon opsional; kirim; sistem menerbitkan nomor `M-…`/`B-…` | Rombongan > 10 diminta menghubungi staf; layanan Penuh/Dijeda/Tutup menolak dengan alasan atau perkiraan buka kembali; retry tidak membuat tiket kedua |
| Pantau antrean (F3, F4, F8) | Pemegang tautan privat | Buka `/tiket/{token}`; lihat posisi, jumlah orang di depan, estimasi dinamis EWMA, penanda hampir tiba, hitung mundur saat Dipanggil; polling otomatis | Link invalid 404; koneksi gagal menampilkan status stale; saat Dijeda tampil alasan jeda dan hitung mundur membeku |
| Batalkan sendiri (F12) | Pelanggan, Waiting/Called | Buka pilihan; pilih alasan wajib; konfirmasi; nomor keluar dari antrean | Alasan wajib; Cancelled terminal; jika Called dan auto-call aktif (serta kapasitas Bawa Pulang tersedia), sistem memanggil tiket berikutnya |
| Pindah layanan (F12) | Pelanggan, Waiting | Konfirmasi tujuan; tiket asal dibatalkan (`service_switch`) dan tiket baru dibuat di akhir antrean tujuan dengan prefiks tujuan | Tujuan harus berbeda dan tidak penuh/tutup; retry mengembalikan tautan pengganti sama; Called/Dijeda ditolak |
| Beri giliran (F12) | Pelanggan, Waiting | Konfirmasi; mundur di belakang hingga tiga Waiting berikutnya pada layanan sama | Jika sudah terakhir, penjelasan tanpa perubahan; nomor tetap, retry tidak memindahkan dua kali; Dijeda ditolak |
| Masuk/keluar | Staf dengan akun terprovisi | Login, session baru; logout mengakhiri session | Kredensial salah ditolak; rate limit terpisah dari polling |
| Tambah pelanggan | Staf login | Isi form `/staf/tambah` (mendukung rombongan > 10 orang); sistem menambahkan di akhir FIFO layanan | Mengikuti kuota, jam pendaftaran, dan mode operasional yang sama |
| Panggil berikutnya (F5, F6) | Staf login, mode Berjalan | Sistem mengunci settings, mengecek kandidat (`expected_ticket_id`) dan kapasitas Bawa Pulang (`Called + Arrived`), lalu memanggil Waiting paling awal | Kapasitas Bawa Pulang penuh atau kandidat berubah menolak panggilan tanpa mencatat event; panggilan kosong aman untuk retry |
| Konfirmasi kedatangan (F6) | Staf, Called, mode Berjalan | Verifikasi pelanggan di lokasi, ubah ke `Arrived` | Pelanggan terlambat tetap dapat diterima selama tiket masih `Called` |
| Selesaikan (F6) | Staf, Arrived | Selesaikan layanan (`Completed`); membebaskan slot kuota/kapasitas dan masuk sampel EWMA | Tidak boleh langsung menyelesaikan `Waiting`/`Called`; tetap diizinkan saat layanan Dijeda/Ditutup |
| Lewati atau perpanjang (F7) | Staf, Called pada/setelah deadline, mode Berjalan | `skip` menandai `Skipped` (terminal); `extend` menambah 15 menit satu kali dan mempertahankan `Called` | Ditolak sebelum deadline; perpanjangan kedua ditolak; UUID mencegah eksekusi ulang |
| Batalkan oleh staf (F7) | Staf, tiket aktif | Pilih alasan wajib, konfirmasi, simpan `Cancelled` | Permintaan pelanggan, gangguan layanan, atau lainnya |
| Atur kuota, kapasitas, jam, dan mode (F6, F10, F13) | Staf login | Atur kuota tiket/batas ETA per layanan, kapasitas Bawa Pulang, nilai awal ETA, auto-call, jam harian WITA, serta Jeda/Tutup dengan alasan preset + catatan opsional | Versi mode menolak aksi stale; Tutup membatalkan `Waiting`/`Called` dengan riwayat; Buka kembali menghapus alasan/catatan |

## Activity flow

```mermaid
flowchart TD
    A(["Mulai"]) --> B["Buka tautan / pilih layanan & bahasa"]
    B --> C{"Status pendaftaran Buka?"}
    C -->|"Tidak: Penuh / Dijeda / Tutup"| C1["Tampilkan status, alasan atau perkiraan buka kembali"]
    C1 --> Z(["Selesai"])
    C -->|Ya| D["Isi nama, jumlah orang (1-10), telepon opsional"]
    D --> E{"Data valid?"}
    E -->|Tidak| D
    E -->|Ya| F["Terbitkan tiket Waiting (M-xxx / B-xxx)"]
    F --> G["Pantau status & estimasi EWMA"]
    G --> H{"Ubah atau batalkan tiket?"}
    H -->|Pindah layanan / Beri giliran| G
    H -->|Batalkan dengan alasan| X["Cancelled (terminal)"]
    H -->|Tetap menunggu| I["Staf panggil FIFO (cek meja DI / kapasitas TA)"]
    I --> J["Called + hitung mundur (15m DI / 10m TA)"]
    J --> K{"Pelanggan tiba?"}
    K -->|Ya| L["Staf konfirmasi Arrived"]
    K -->|Belum| M{"Batas hadir terlewati?"}
    M -->|Tidak| K
    M -->|Ya| N{"Keputusan staf?"}
    N -->|"Perpanjang 15 menit (maks 1x)"| J
    N -->|Lewati| S["Skipped (terminal)"]
    N -->|Tunggu / check-in terlambat| L
    L --> O["Tandai Completed & perbarui sampel EWMA"]
    X --> Z
    S --> Z
    O --> Z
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
    S->>C: POST /staf/panggil + CSRF + queue_type + operation_id + expected_ticket_id
    C->>Q: callNext(operation, staff, queueType, expectedTicketId)
    Q->>DB: BEGIN, lock singleton queue_settings
    alt Operation sudah diproses
        DB-->>Q: Event hasil sebelumnya
    else Operation baru
        Q->>Q: Cek mode Open & kapasitas Bawa Pulang (Called+Arrived)
        Q->>DB: Lock Waiting terdepan (queue_order, number)
        Q->>Q: Verifikasi expected_ticket_id
        Q->>DB: Simpan Called + deadline (15m/10m) + event
    end
    Q->>DB: COMMIT
    Q-->>C: Tiket atau hasil kosong
    C-->>S: Dasbor terbaru
    P->>CC: Poll GET /tiket/{token}/status
    CC->>DB: Verifikasi SHA-256 token, baca status, mode/alasan, dan snapshot EWMA
    DB-->>CC: Data tiket & antrean layanan terkait
    CC-->>P: Payload JSON aman tanpa nama/telepon/hash
```

Diagram ini merefleksikan implementasi aplikasi per 21 Desember 2026 (`4029290`). Paket lengkap 5 diagram sequence formal berpola BCE (`SD-01`–`SD-05`) telah diekspor pada `A\docs\Deliverables\sequence-diagrams\`, sedangkan diagram formal lain (activity, class diagram Pertemuan 08, ERD) dan sinkronisasi prototype klik Figma tetap perlu dilengkapi untuk paket laporan akhir.
