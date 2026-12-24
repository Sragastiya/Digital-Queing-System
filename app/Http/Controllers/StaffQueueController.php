<?php

namespace App\Http\Controllers;

use App\Enums\QueueOperationMode;
use App\Enums\QueueOperationReason;
use App\Enums\QueueType;
use App\Enums\StaffCancellationReason;
use App\Enums\TicketStatus;
use App\Http\Requests\JoinQueueRequest;
use App\Models\QueueEvent;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Services\HourlySummaryService;
use App\Services\QrCodeService;
use App\Services\QueueAdmissionService;
use App\Services\QueueService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffQueueController extends Controller
{
    public function __construct(
        private readonly QueueAdmissionService $admissions,
        private readonly QueueService $queue,
    ) {
    }

    private function recentCalledCancellations(): Collection
    {
        // Staff need to see these even when viewing the other service or filtering the list.
        return QueueEvent::query()->where('actor', 'customer')->where('action', 'cancel')
            ->where('from_status', TicketStatus::Called->value)->where('to_status', TicketStatus::Cancelled->value)
            ->whereNotNull('queue_ticket_id')
            ->with(['ticket:id,number,queue_type', 'relatedTicket:id,number,queue_type'])->latest('id')->limit(5)->get();
    }

    private function data(Request $request): array
    {
        $filter = $request->validate(['queue_type' => ['nullable', Rule::enum(QueueType::class)], 'q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', Rule::enum(TicketStatus::class)]], [
            'queue_type.enum' => 'Pilih jenis layanan yang tersedia.',
            'q.string' => 'Pencarian harus berupa teks.',
            'q.max' => 'Pencarian maksimal :max karakter.',
            'status.enum' => 'Pilih status antrean yang tersedia.',
        ]);
        $queueType = QueueType::from($filter['queue_type'] ?? QueueType::DineIn->value);
        $queueQuery = QueueTicket::where('queue_type', $queueType);
        $query = clone $queueQuery;
        if ($q = $filter['q'] ?? null) {
            $trimmed = trim($q);
            $matchedNumber = null;
            if (preg_match('/^([A-Za-z])-?0*(\d+)$/', $trimmed, $matches)) {
                $digits = ltrim($matches[2], '0');
                if (strtoupper($matches[1]) === $queueType->prefix() && $digits !== '' && strlen($digits) <= 18) {
                    $matchedNumber = (int) $digits;
                }
            } elseif (ctype_digit($trimmed)) {
                $digits = ltrim($trimmed, '0');
                if ($digits !== '' && strlen($digits) <= 18) {
                    $matchedNumber = (int) $digits;
                }
            }
            $query->where(function ($builder) use ($q, $matchedNumber) {
                $builder->where('customer_name', 'like', '%'.$q.'%');
                if ($matchedNumber !== null) {
                    $builder->orWhere('number', $matchedNumber);
                }
            });
        }
        if ($status = $filter['status'] ?? null) {
            $query->where('status', $status);
        }
        $counts = (clone $queueQuery)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $queueCounts = QueueTicket::where('status', 'waiting')->selectRaw('queue_type, COUNT(*) AS total')->groupBy('queue_type')->pluck('total', 'queue_type');
        $settings = QueueSetting::findOrFail(1);

        return ['tickets' => $query->withExists('deadlineExtensions')->orderBy('queue_order')->orderBy('number')->paginate(15)->withQueryString(),
            'pending' => (clone $queueQuery)->withExists('deadlineExtensions')->whereIn('status', ['called', 'arrived'])->orderBy('number')->get(),
            'counts' => $counts, 'queueCounts' => $queueCounts, 'queueType' => $queueType, 'queueTypes' => QueueType::cases(),
            'settings' => $settings, 'operation' => (string) Str::uuid(),
            'nextWaiting' => QueueTicket::waitingInCallOrder($queueType)->first(['id', 'number', 'queue_type', 'party_size']),
            'registrationState' => $this->admissions->status($settings, $queueType),
            'takeawayCapacity' => $this->queue->takeawayCapacityState($settings),
            'pauseReasons' => QueueOperationReason::forMode(QueueOperationMode::Paused),
            'closeReasons' => QueueOperationReason::forMode(QueueOperationMode::Closed)];
    }

    public function index(Request $request)
    {
        return response()->view('staff.dashboard', $this->data($request) + [
            'calledCancellations' => $this->recentCalledCancellations(),
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function poll(Request $request)
    {
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $data = $this->data($request);
        $cancellations = $this->recentCalledCancellations();

        return response()->json([
            'queue_type' => $data['queueType']->value,
            'html' => view('staff.partials.board', $data)->render(),
            'cancellations_html' => view('staff.partials.cancellation-notices', ['calledCancellations' => $cancellations])->render(),
            'latest_cancellation_id' => $cancellations->first()?->id,
            'takeaway_capacity' => $data['takeawayCapacity'],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function summary(Request $request, HourlySummaryService $hourlySummary)
    {
        $filter = $request->validate([
            'tanggal' => ['nullable', 'date_format:Y-m-d'],
            'queue_type' => ['nullable', Rule::enum(QueueType::class)],
            'semua_jam' => ['nullable', 'boolean'],
        ], [
            'tanggal.date_format' => 'Format tanggal harus YYYY-MM-DD.',
            'queue_type.enum' => 'Pilih jenis layanan yang tersedia.',
            'semua_jam.boolean' => 'Pilihan tampilan jam tidak valid.',
        ]);

        $date = $filter['tanggal'] ?? now()->timezone(HourlySummaryService::TIMEZONE)->format('Y-m-d');
        $queueType = isset($filter['queue_type']) ? QueueType::from($filter['queue_type']) : null;
        $includeEmptyHours = $request->boolean('semua_jam');
        $summary = $hourlySummary->forDate($date, $queueType, $includeEmptyHours);

        if ($request->expectsJson()) {
            return response()->json($summary)->header('Cache-Control', 'no-store, private');
        }

        return response()->view('staff.summary', [
            'summary' => $summary,
            'queueTypes' => QueueType::cases(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function qr(Request $request, QrCodeService $qr)
    {
        $defaultUrl = $qr->defaultOriginUrl($request);
        $rawUrl = $request->query('url');
        $customInput = '';
        $targetUrl = $defaultUrl;
        $urlError = null;

        if ($rawUrl !== null && ! is_string($rawUrl)) {
            $urlError = 'Format alamat pendaftaran tidak valid.';
        } elseif (is_string($rawUrl)) {
            $customInput = trim($rawUrl);
            if ($customInput !== '') {
                try {
                    $targetUrl = $qr->normalizeRegistrationUrl($customInput);
                } catch (\InvalidArgumentException $e) {
                    $urlError = $e->getMessage();
                }
            }
        }

        $isCustomUrl = $urlError === null && $targetUrl !== $defaultUrl;
        $svg = $qr->toSvg(
            $targetUrl,
            quietZone: 4,
            ariaLabel: 'Kode QR pendaftaran antrean '.$targetUrl,
        );

        return response()->view('staff.qr', [
            'targetUrl' => $targetUrl,
            'defaultUrl' => $defaultUrl,
            'displayUrl' => rtrim($targetUrl, '/'),
            'inputUrl' => $urlError !== null ? $customInput : $targetUrl,
            'urlError' => $urlError,
            'isCustomUrl' => $isCustomUrl,
            'isLocalhost' => $qr->isLocalhostUrl($targetUrl),
            'qrSvg' => $svg,
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function qrSvg(Request $request, QrCodeService $qr)
    {
        $errorHeaders = [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $defaultUrl = $qr->defaultOriginUrl($request);
        $rawUrl = $request->query('url');
        if ($rawUrl !== null && ! is_string($rawUrl)) {
            return response('Format alamat pendaftaran tidak valid.', 422, $errorHeaders);
        }

        $customInput = is_string($rawUrl) ? trim($rawUrl) : '';

        try {
            $targetUrl = $customInput !== ''
                ? $qr->normalizeRegistrationUrl($customInput)
                : $defaultUrl;
        } catch (\InvalidArgumentException $e) {
            return response($e->getMessage(), 422, $errorHeaders);
        }

        $svg = $qr->toSvg(
            $targetUrl,
            quietZone: 4,
            ariaLabel: 'Kode QR pendaftaran antrean '.$targetUrl,
        );

        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="qr-antrean-bu-andika.svg"',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function create(Request $request)
    {
        $data = $request->validate(['queue_type' => ['nullable', Rule::enum(QueueType::class)]]);

        return view('staff.add', [
            'queueTypes' => QueueType::cases(), 'selectedQueueType' => $data['queue_type'] ?? QueueType::DineIn->value,
            'operation' => (string) Str::uuid(), 'token' => bin2hex(random_bytes(32)), 'registrationStates' => $this->admissions->statuses(),
        ]);
    }

    public function store(JoinQueueRequest $request, QueueService $queue)
    {
        $data = $request->validated();
        $ticket = $queue->issue($data, $data['access_token'], $data['operation_id'], $request->user()->id);

        return redirect()->route('staff.index', ['queue_type' => $ticket->queue_type->value])
            ->with('notice', $ticket->displayNumber().' ditambahkan ke antrean '.$ticket->queue_type->label().'.')
            ->with('created_ticket_link', [
                'number' => $ticket->displayNumber(),
                'service' => $ticket->queue_type->label(),
                'url' => route('ticket.show', ['token' => $data['access_token']]),
            ]);
    }

    public function call(Request $request, QueueService $queue)
    {
        $data = $request->validate(['operation_id' => ['required', 'uuid'], 'queue_type' => ['required', Rule::enum(QueueType::class)],
            'expected_ticket_id' => ['nullable', 'integer', 'min:1']], [
            'queue_type.required' => 'Pilih jenis layanan sebelum memanggil pelanggan.',
            'queue_type.enum' => 'Pilih jenis layanan yang tersedia.',
        ]);
        $queueType = QueueType::from($data['queue_type']);
        $expected = isset($data['expected_ticket_id']) ? (int) $data['expected_ticket_id'] : null;
        $ticket = $queue->callNext($data['operation_id'], $request->user()->id, $queueType, $expected);

        return redirect()->route('staff.index', ['queue_type' => $queueType->value])->with('notice', $ticket ? $ticket->displayNumber().' dipanggil di antrean '.$queueType->label().'.' : 'Tidak ada pelanggan yang menunggu di antrean '.$queueType->label().'.');
    }

    public function quotaSettings(Request $request, QueueService $queue)
    {
        $data = $request->validate([
            'queue_type' => ['required', Rule::enum(QueueType::class)],
            'active_ticket_quota' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'max_eta_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,1440'],
        ], [
            'queue_type.required' => 'Pilih jenis layanan.',
            'queue_type.enum' => 'Pilih jenis layanan yang tersedia.',
            'active_ticket_quota.integer' => 'Kuota harus berupa bilangan bulat.',
            'active_ticket_quota.min' => 'Kuota minimal :min tiket.',
            'active_ticket_quota.max' => 'Kuota maksimal :max tiket.',
            'max_eta_minutes.integer' => 'Batas perkiraan harus berupa bilangan bulat.',
            'max_eta_minutes.between' => 'Batas perkiraan harus antara 1 dan 1.440 menit.',
        ]);
        $queueType = QueueType::from($data['queue_type']);
        $quota = isset($data['active_ticket_quota']) ? (int) $data['active_ticket_quota'] : null;
        $queue->updateActiveTicketQuota($queueType, $quota, array_intersect_key($data, ['max_eta_minutes' => true]));

        return redirect()->route('staff.index', ['queue_type' => $queueType->value])
            ->with('notice', 'Batas pendaftaran '.$queueType->label().' diperbarui.');
    }

    public function capacitySettings(Request $request, QueueService $queue)
    {
        $data = $request->validate([
            'queue_type' => ['nullable', Rule::enum(QueueType::class)],
            'takeaway_processing_capacity' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ], [
            'queue_type.enum' => 'Pilih jenis layanan yang tersedia.',
            'takeaway_processing_capacity.integer' => 'Kapasitas layanan harus berupa bilangan bulat.',
            'takeaway_processing_capacity.min' => 'Kapasitas layanan minimal :min pesanan.',
            'takeaway_processing_capacity.max' => 'Kapasitas layanan maksimal :max pesanan.',
        ]);
        $capacity = isset($data['takeaway_processing_capacity']) ? (int) $data['takeaway_processing_capacity'] : null;
        $queue->updateTakeawayProcessingCapacity($capacity);

        return redirect()->route('staff.index', ['queue_type' => $data['queue_type'] ?? QueueType::Takeaway->value])
            ->with('notice', $capacity !== null
                ? 'Kapasitas layanan Bawa Pulang diperbarui (maksimal '.$capacity.' pesanan diproses bersamaan).'
                : 'Batas kapasitas layanan Bawa Pulang dinonaktifkan.');
    }

    public function operationsMode(Request $request, QueueService $queue)
    {
        $base = $request->validate([
            'mode' => ['required', Rule::enum(QueueOperationMode::class)],
            'version' => ['required', 'integer', 'min:0'],
            'queue_type' => ['nullable', Rule::enum(QueueType::class)],
        ], [
            'mode.required' => 'Pilih tindakan operasional.',
            'mode.enum' => 'Pilih tindakan operasional yang tersedia.',
            'version.required' => 'Muat ulang dasbor sebelum mengubah status operasional.',
        ]);
        $mode = QueueOperationMode::from($base['mode']);
        $extra = [];
        if ($mode !== QueueOperationMode::Open) {
            $allowedReasons = array_column(QueueOperationReason::forMode($mode), 'value');
            $extra = $request->validate([
                'reason' => ['required', Rule::in($allowedReasons)],
                'note' => ['nullable', 'string', 'max:160'],
            ], [
                'reason.required' => 'Pilih alasan sebelum mengubah status operasional.',
                'reason.in' => 'Pilih alasan yang sesuai dengan tindakan operasional.',
                'note.string' => 'Catatan tambahan harus berupa teks.',
                'note.max' => 'Catatan tambahan maksimal :max karakter.',
            ]);
        }
        $queue->changeOperationMode(
            $mode,
            (int) $base['version'],
            $request->user()->id,
            $extra['reason'] ?? null,
            $extra['note'] ?? null,
        );

        return redirect()->route('staff.index', ['queue_type' => $base['queue_type'] ?? QueueType::DineIn->value])
            ->with('notice', 'Status operasional restoran: '.$mode->label().'.');
    }

    public function operatingHours(Request $request, QueueService $queue)
    {
        $data = $request->validate([
            'registration_opens_at' => ['nullable', 'required_with:restaurant_closes_at,registration_cutoff_minutes', 'date_format:H:i'],
            'restaurant_closes_at' => ['nullable', 'required_with:registration_opens_at,registration_cutoff_minutes', 'date_format:H:i'],
            'registration_cutoff_minutes' => ['nullable', 'required_with:registration_opens_at,restaurant_closes_at', 'integer', 'between:30,60'],
            'queue_type' => ['nullable', Rule::enum(QueueType::class)],
        ], [
            'registration_opens_at.required_with' => 'Masukkan jam buka pendaftaran.',
            'restaurant_closes_at.required_with' => 'Masukkan jam tutup restoran.',
            'registration_cutoff_minutes.required_with' => 'Pilih batas pendaftaran sebelum jam tutup.',
            'registration_cutoff_minutes.between' => 'Batas pendaftaran harus antara 30 dan 60 menit sebelum tutup.',
        ]);
        $opening = $data['registration_opens_at'] ?? null;
        $closing = $data['restaurant_closes_at'] ?? null;
        $cutoff = isset($data['registration_cutoff_minutes']) ? (int) $data['registration_cutoff_minutes'] : null;
        if ($opening !== null && QueueSetting::operatingMinutes($opening, $closing) <= $cutoff) {
            throw ValidationException::withMessages(['restaurant_closes_at' => 'Jam buka dan tutup harus berbeda dengan durasi layanan lebih panjang dari batas pendaftaran.']);
        }
        $queue->updateOperatingHours($opening, $closing, $cutoff);

        return redirect()->route('staff.index', ['queue_type' => $data['queue_type'] ?? QueueType::DineIn->value])
            ->with('notice', 'Jam pendaftaran restoran diperbarui.');
    }

    public function transition(Request $request, QueueTicket $ticket, string $action, QueueService $queue)
    {
        $reasons = [...array_column(StaffCancellationReason::cases(), 'value'), 'skipped', 'no_show'];
        $data = $request->validate([
            'operation_id' => ['required', 'uuid'],
            'queue_type' => ['required', Rule::enum(QueueType::class)],
            'reason' => $action === 'cancel' ? ['required', Rule::in($reasons)] : ['prohibited'],
        ], [
            'reason.required' => 'Pilih alasan pembatalan.',
            'reason.in' => 'Pilih alasan pembatalan yang tersedia.',
        ]);
        if ($data['queue_type'] !== $ticket->queue_type->value) {
            throw ValidationException::withMessages(['queue_type' => 'Tiket tidak termasuk antrean yang dipilih. Periksa jenis layanan tiket.']);
        }
        $queue->transition($ticket, $action, $data['operation_id'], $request->user()->id, $data['reason'] ?? null);

        $notice = match ($action) {
            'skip' => 'Nomor '.$ticket->displayNumber().' dilewati.',
            'extend' => 'Batas hadir '.$ticket->displayNumber().' diperpanjang 15 menit.',
            default => 'Status '.$ticket->displayNumber().' diperbarui.',
        };

        return redirect()->route('staff.index', ['queue_type' => $ticket->queue_type->value])->with('notice', $notice);
    }

    public function settings(Request $request)
    {
        $data = $request->validate([
            'queue_type' => ['nullable', Rule::enum(QueueType::class)],
            'dine_in_seed_minutes' => ['nullable', 'numeric', 'min:0.5', 'max:1440'],
            'takeaway_seed_minutes' => ['nullable', 'numeric', 'min:0.5', 'max:1440'],
        ], [
            'dine_in_seed_minutes.numeric' => 'Nilai awal Makan di Tempat harus berupa angka.',
            'dine_in_seed_minutes.min' => 'Nilai awal Makan di Tempat minimal :min menit.',
            'dine_in_seed_minutes.max' => 'Nilai awal Makan di Tempat maksimal :max menit.',
            'takeaway_seed_minutes.numeric' => 'Nilai awal Bawa Pulang harus berupa angka.',
            'takeaway_seed_minutes.min' => 'Nilai awal Bawa Pulang minimal :min menit.',
            'takeaway_seed_minutes.max' => 'Nilai awal Bawa Pulang maksimal :max menit.',
        ]);
        $settings = QueueSetting::findOrFail(1);
        if (! $settings->seedAvailable(QueueType::DineIn) || ! $settings->seedAvailable(QueueType::Takeaway)) {
            throw ValidationException::withMessages(['dine_in_seed_minutes' => 'Pengaturan nilai awal perkiraan belum tersedia pada instalasi ini.']);
        }
        $settings->update([
            'dine_in_seed_minutes' => $data['dine_in_seed_minutes'] ?? null,
            'takeaway_seed_minutes' => $data['takeaway_seed_minutes'] ?? null,
        ]);

        return redirect()->route('staff.index', ['queue_type' => $data['queue_type'] ?? QueueType::DineIn->value])->with('notice', 'Nilai awal perkiraan tunggu diperbarui. Nilai ini masih perlu validasi operasional.');
    }

    public function autoCallSettings(Request $request)
    {
        $data = $request->validate([
            'queue_type' => ['required', Rule::enum(QueueType::class)],
            'enabled' => ['required', 'boolean'],
        ], [
            'queue_type.required' => 'Pilih jenis layanan.',
            'queue_type.enum' => 'Pilih jenis layanan yang tersedia.',
            'enabled.required' => 'Pilih status panggilan otomatis.',
            'enabled.boolean' => 'Pilih status panggilan otomatis yang tersedia.',
        ]);
        $queueType = QueueType::from($data['queue_type']);
        $settings = QueueSetting::findOrFail(1);
        if (! $settings->autoCallAvailable($queueType)) {
            throw ValidationException::withMessages(['enabled' => 'Panggilan otomatis belum tersedia pada instalasi ini.']);
        }
        $enabled = $request->boolean('enabled');
        $settings->update([QueueSetting::autoCallAttribute($queueType) => $enabled]);

        return redirect()->route('staff.index', ['queue_type' => $queueType->value])
            ->with('notice', 'Panggilan otomatis '.$queueType->label().($enabled ? ' diaktifkan.' : ' dinonaktifkan.'));
    }
}
