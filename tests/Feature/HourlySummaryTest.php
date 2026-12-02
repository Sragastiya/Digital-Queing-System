<?php

namespace Tests\Feature;

use App\Enums\QueueType;
use App\Models\QueueTicket;
use App\Models\User;
use App\Services\QueueService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HourlySummaryTest extends TestCase
{
    use RefreshDatabase;

    private function issueAtWita(string $witaTime, QueueType $type, int $partySize = 2, string $name = 'Rahasia Pelanggan'): QueueTicket
    {
        $this->travelTo(CarbonImmutable::parse($witaTime, 'Asia/Makassar')->utc());

        return app(QueueService::class)->issue([
            'queue_type' => $type->value,
            'customer_name' => $name,
            'party_size' => $partySize,
            'phone' => '081234567899',
        ], bin2hex(random_bytes(32)), (string) Str::uuid());
    }

    public function test_summary_requires_staff_authentication_and_validates_query_filters(): void
    {
        $this->get('/staf/ringkasan')->assertRedirect(route('login'));
        $this->getJson('/staf/ringkasan')->assertUnauthorized();

        $this->actingAs(User::factory()->create());

        $this->getJson('/staf/ringkasan?tanggal=not-a-date')
            ->assertUnprocessable()->assertJsonValidationErrors('tanggal');
        $this->getJson('/staf/ringkasan?tanggal=2026-02-30')
            ->assertUnprocessable()->assertJsonValidationErrors('tanggal');
        $this->getJson('/staf/ringkasan?queue_type=invalid')
            ->assertUnprocessable()->assertJsonValidationErrors('queue_type');
        $this->getJson('/staf/ringkasan?semua_jam=nope')
            ->assertUnprocessable()->assertJsonValidationErrors('semua_jam');
    }

    public function test_summary_buckets_by_wita_hours_handles_midnight_filters_and_omits_pii(): void
    {
        $staff = User::factory()->create();
        $queue = app(QueueService::class);

        // Previous WITA day (23:30 WITA = 15:30 UTC on Dec 1) -> must NOT appear on Dec 2.
        $this->issueAtWita('2026-12-01 23:30:00', QueueType::DineIn, 4, 'Nama Kemarin Rahasia');

        // Target WITA day: 2026-12-02
        // 00:15 WITA (= 2026-12-01 16:15 UTC) -> hour 0 on Dec 2 (tests UTC/WITA midnight split).
        $early = $this->issueAtWita('2026-12-02 00:15:00', QueueType::Takeaway, 1, 'Nama Dini Hari Rahasia');

        // 12:10, 12:25, 12:40 WITA -> 3 tickets in hour 12 (peak hour).
        $lunch1 = $this->issueAtWita('2026-12-02 12:10:00', QueueType::DineIn, 4, 'Nama Siang Satu');
        $lunch2 = $this->issueAtWita('2026-12-02 12:25:00', QueueType::DineIn, 2, 'Nama Siang Dua');
        $lunch3 = $this->issueAtWita('2026-12-02 12:40:00', QueueType::Takeaway, 3, 'Nama Siang Tiga');

        // 19:05 WITA -> 1 ticket in hour 19.
        $dinner = $this->issueAtWita('2026-12-02 19:05:00', QueueType::Takeaway, 2, 'Nama Malam Rahasia');

        // Next WITA day (00:05 WITA on Dec 3) -> must NOT appear on Dec 2.
        $this->issueAtWita('2026-12-03 00:05:00', QueueType::DineIn, 5, 'Nama Besok Rahasia');

        // Apply distinct statuses on Dec 2 tickets (first DineIn call claims the Dec 1 ticket, second claims lunch1).
        $this->travelTo(CarbonImmutable::parse('2026-12-02 13:00:00', 'Asia/Makassar')->utc());
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn); // Dec 1 ticket
        $calledLunch1 = $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn); // lunch1 -> Called
        $this->assertSame($lunch1->id, $calledLunch1->id);
        $queue->transition($calledLunch1, 'arrive', (string) Str::uuid(), $staff->id);
        $queue->transition($calledLunch1->fresh(), 'complete', (string) Str::uuid(), $staff->id); // completed
        $queue->transition($lunch2->fresh(), 'cancel', (string) Str::uuid(), null, 'too_long'); // cancelled
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway); // early -> Called
        $this->travelTo($early->fresh()->arrival_deadline);
        $queue->transition($early->fresh(), 'skip', (string) Str::uuid(), $staff->id); // skipped
        // lunch3 & dinner remain active (Waiting).

        $this->actingAs($staff);

        // Default view (non-empty hours only) for 2026-12-02.
        $json = $this->getJson('/staf/ringkasan?tanggal=2026-12-02')->assertOk();
        $json->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('date', '2026-12-02')
            ->assertJsonPath('timezone', 'WITA')
            ->assertJsonPath('queue_type', null)
            ->assertJsonPath('include_empty_hours', false)
            ->assertJsonPath('totals.total', 5)
            ->assertJsonPath('totals.dine_in', 2)
            ->assertJsonPath('totals.takeaway', 3)
            ->assertJsonPath('totals.people', 12)
            ->assertJsonPath('totals.active', 2)
            ->assertJsonPath('totals.completed', 1)
            ->assertJsonPath('totals.skipped', 1)
            ->assertJsonPath('totals.cancelled', 1)
            ->assertJsonPath('active_hours_count', 3)
            ->assertJsonPath('peak_hour.hour', 12)
            ->assertJsonPath('peak_hour.label', '12.00–13.00 WITA')
            ->assertJsonPath('peak_hour.total', 3)
            ->assertJsonCount(3, 'hours')
            ->assertJsonPath('hours.0.hour', 0)
            ->assertJsonPath('hours.0.total', 1)
            ->assertJsonPath('hours.0.skipped', 1)
            ->assertJsonPath('hours.1.hour', 12)
            ->assertJsonPath('hours.1.total', 3)
            ->assertJsonPath('hours.1.dine_in', 2)
            ->assertJsonPath('hours.1.takeaway', 1)
            ->assertJsonPath('hours.1.people', 9)
            ->assertJsonPath('hours.1.bar_percent', 100)
            ->assertJsonPath('hours.2.hour', 19)
            ->assertJsonPath('hours.2.total', 1);

        // No customer PII in JSON or HTML response.
        $body = $json->getContent();
        $this->assertStringNotContainsString('Nama Siang Satu', $body);
        $this->assertStringNotContainsString('081234567899', $body);

        $html = $this->get('/staf/ringkasan?tanggal=2026-12-02')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewHas('summary', fn (array $summary) => $summary['totals']['total'] === 5 && $summary['peak_hour']['hour'] === 12);
        $this->assertStringNotContainsString('Nama Siang Satu', $html->getContent());
        $this->assertStringNotContainsString('081234567899', $html->getContent());

        // Show all 24 hours when semua_jam=1.
        $this->getJson('/staf/ringkasan?tanggal=2026-12-02&semua_jam=1')->assertOk()
            ->assertJsonPath('include_empty_hours', true)
            ->assertJsonCount(24, 'hours')
            ->assertJsonPath('hours.1.total', 0)
            ->assertJsonPath('hours.12.total', 3);

        // Service filter isolates Dine-in only.
        $this->getJson('/staf/ringkasan?tanggal=2026-12-02&queue_type=dine_in')->assertOk()
            ->assertJsonPath('queue_type', 'dine_in')
            ->assertJsonPath('totals.total', 2)
            ->assertJsonPath('totals.takeaway', 0)
            ->assertJsonPath('totals.people', 6)
            ->assertJsonCount(1, 'hours')
            ->assertJsonPath('hours.0.hour', 12);

        // Previous WITA day has the 23:30 WITA ticket only.
        $this->getJson('/staf/ringkasan?tanggal=2026-12-01')->assertOk()
            ->assertJsonPath('totals.total', 1)
            ->assertJsonCount(1, 'hours')
            ->assertJsonPath('hours.0.hour', 23);
    }

    public function test_empty_day_and_tied_peak_hours_are_reported_cleanly(): void
    {
        $this->actingAs(User::factory()->create());

        // Empty day returns zero totals, null peak_hour, and empty hours list (or 24 zero rows when semua_jam=1).
        $this->getJson('/staf/ringkasan?tanggal=2026-12-05')->assertOk()
            ->assertJsonPath('totals.total', 0)
            ->assertJsonPath('peak_hour', null)
            ->assertJsonPath('active_hours_count', 0)
            ->assertJsonCount(0, 'hours');

        $this->getJson('/staf/ringkasan?tanggal=2026-12-05&semua_jam=1')->assertOk()
            ->assertJsonCount(24, 'hours')
            ->assertJsonPath('hours.0.bar_percent', 0);

        // Tied peak hours (12.00 and 18.00 each have 2 tickets).
        $this->issueAtWita('2026-12-06 12:10:00', QueueType::DineIn, 2);
        $this->issueAtWita('2026-12-06 12:45:00', QueueType::Takeaway, 1);
        $this->issueAtWita('2026-12-06 18:05:00', QueueType::DineIn, 3);
        $this->issueAtWita('2026-12-06 18:50:00', QueueType::Takeaway, 2);

        $this->getJson('/staf/ringkasan?tanggal=2026-12-06')->assertOk()
            ->assertJsonPath('peak_hour.hour', 12)
            ->assertJsonPath('peak_hour.total', 2)
            ->assertJsonPath('peak_hour.tied_hours', ['12.00–13.00 WITA', '18.00–19.00 WITA']);
    }

    public function test_staff_navigation_and_summary_view_render_filters_metrics_table_tied_peaks_and_empty_state(): void
    {
        $staff = User::factory()->create();
        $queue = app(QueueService::class);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 14:00:00', 'Asia/Makassar')->utc());
        $this->actingAs($staff);

        // Staff dashboard marks Kelola antrean active and exposes Ringkasan per jam link.
        $dashboardHtml = $this->get('/staf')->assertOk()
            ->assertSee('Kelola antrean')
            ->assertSee('Ringkasan per jam')
            ->assertSee('href="'.route('staff.summary').'"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/class="sidebar-link nav-active"[^>]*href="'.preg_quote(route('staff.index'), '/').'"[^>]*aria-current="page"/', $dashboardHtml);
        $this->assertDoesNotMatchRegularExpression('/class="sidebar-link nav-active"[^>]*href="'.preg_quote(route('staff.summary'), '/').'"/', $dashboardHtml);

        // Default summary on an empty today shows empty state, no Reset link, and marks Ringkasan per jam active.
        $emptyTodayResponse = $this->get('/staf/ringkasan')->assertOk()
            ->assertSee('Ringkasan antrean per jam')
            ->assertSee('name="tanggal"', false)
            ->assertSee('name="queue_type"', false)
            ->assertSee('name="semua_jam"', false)
            ->assertSee('Tampilkan semua 24 jam')
            ->assertSee('Terapkan')
            ->assertSee('Belum ada antrean')
            ->assertSee('—')
            ->assertDontSee('>Reset<', false)
            ->assertDontSee('class="summary-table"', false);
        $emptyTodayHtml = $emptyTodayResponse->getContent();
        $this->assertMatchesRegularExpression('/class="sidebar-link nav-active"[^>]*href="'.preg_quote(route('staff.summary'), '/').'"[^>]*aria-current="page"/', $emptyTodayHtml);
        $this->assertDoesNotMatchRegularExpression('/class="sidebar-link nav-active"[^>]*href="'.preg_quote(route('staff.index'), '/').'"/', $emptyTodayHtml);

        // Empty day with semua_jam=1 shows all 24 hours in table plus Reset link.
        $allHoursEmpty = $this->get('/staf/ringkasan?tanggal=2026-12-05&semua_jam=1')->assertOk()
            ->assertSee('class="summary-table"', false)
            ->assertSee('24 jam ditampilkan')
            ->assertSee('00.00–01.00 WITA')
            ->assertSee('23.00–24.00 WITA')
            ->assertSee('width: 0%', false)
            ->assertSee('>Reset<', false)
            ->getContent();
        $this->assertSame(24, substr_count($allHoursEmpty, 'data-label="Jam (WITA)"'));

        // Empty non-today date (default semua_jam=0) shows quick link to Lihat hari ini and semua_jam=1.
        $this->get('/staf/ringkasan?tanggal=2026-12-05')->assertOk()
            ->assertSee('Belum ada antrean pada')
            ->assertSee('Lihat hari ini')
            ->assertSee('semua_jam=1', false);

        // Populate 2026-12-02 with mixed services, statuses, and a single peak hour (12.00).
        $t1 = $this->issueAtWita('2026-12-02 12:05:00', QueueType::DineIn, 4, 'Rahasia Visual Satu');
        $t2 = $this->issueAtWita('2026-12-02 12:20:00', QueueType::Takeaway, 2, 'Rahasia Visual Dua');
        $t3 = $this->issueAtWita('2026-12-02 19:10:00', QueueType::Takeaway, 3, 'Rahasia Visual Tiga');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 13:00:00', 'Asia/Makassar')->utc());
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn);
        $queue->transition($t1->fresh(), 'arrive', (string) Str::uuid(), $staff->id);
        $queue->transition($t1->fresh(), 'complete', (string) Str::uuid(), $staff->id);
        $queue->transition($t2->fresh(), 'cancel', (string) Str::uuid(), null, 'plans_changed');

        $populatedHtml = $this->get('/staf/ringkasan?tanggal=2026-12-02')->assertOk()
            ->assertSee('Total antrean')
            ->assertSee('9 orang')
            ->assertSee('Jam tersibuk')
            ->assertSee('12.00–13.00 WITA')
            ->assertSee('2 antrean pada jam puncak')
            ->assertSee('Rincian layanan')
            ->assertSee('Makan di Tempat: 1 · Bawa Pulang: 2')
            ->assertSee('Selesai: 1 · Aktif: 1 · Dilewati: 0 · Dibatalkan: 1')
            ->assertSee('Jam (WITA)')
            ->assertSee('19.00–20.00 WITA')
            ->assertSee('Puncak')
            ->assertSee('width: 100%', false)
            ->assertSee('width: 50%', false)
            ->assertDontSee('Rahasia Visual Satu')
            ->assertDontSee('081234567899')
            ->getContent();
        $this->assertSame(2, substr_count($populatedHtml, 'data-label="Jam (WITA)"'));

        // Tied peak hours render both tied hour labels cleanly in the peak card and mark both rows.
        $this->issueAtWita('2026-12-06 12:15:00', QueueType::DineIn, 2);
        $this->issueAtWita('2026-12-06 18:15:00', QueueType::Takeaway, 2);
        $tiedHtml = $this->get('/staf/ringkasan?tanggal=2026-12-06')->assertOk()
            ->assertSee('1 antrean (seri: 12.00–13.00 WITA, 18.00–19.00 WITA)')
            ->getContent();
        $this->assertSame(2, substr_count($tiedHtml, 'summary-peak-badge'));
    }
}
