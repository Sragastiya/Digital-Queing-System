<?php

namespace Tests\Feature;

use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Models\User;
use App\Services\QueueService;
use App\Services\WaitEstimateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WaitEstimateTest extends TestCase
{
    use RefreshDatabase;

    private function issue(QueueType $type, int $partySize = 2, string $name = 'Pelanggan ETA'): array
    {
        $token = bin2hex(random_bytes(32));
        $ticket = app(QueueService::class)->issue([
            'queue_type' => $type->value,
            'customer_name' => $name,
            'party_size' => $partySize,
        ], $token, (string) Str::uuid());

        return [$ticket->fresh(), $token];
    }

    private function recordCompleted(QueueType $type, int $partySize, int $calledMinutesAgo, int $completedMinutesAgo): QueueTicket
    {
        [$ticket] = $this->issue($type, $partySize);
        $calledAt = now()->subMinutes($calledMinutesAgo);
        $completedAt = now()->subMinutes($completedMinutesAgo);
        $ticket->update([
            'status' => TicketStatus::Completed,
            'called_at' => $calledAt,
            'arrival_deadline' => $calledAt->copy()->addMinutes(15),
            'arrived_at' => $calledAt->copy()->addMinutes(2),
            'completed_at' => $completedAt,
        ]);

        return $ticket->fresh();
    }

    public function test_dine_in_uses_people_weighted_seed_and_range_while_takeaway_uses_ticket_seed(): void
    {
        QueueSetting::findOrFail(1)->update([
            'dine_in_seed_minutes' => 2.5,
            'takeaway_seed_minutes' => 5,
        ]);
        $this->issue(QueueType::DineIn, 3);
        $this->issue(QueueType::DineIn, 5);
        [$dineTarget, $dineToken] = $this->issue(QueueType::DineIn, 2);

        $this->issue(QueueType::Takeaway, 4);
        $this->issue(QueueType::Takeaway, 6);
        [$takeTarget, $takeToken] = $this->issue(QueueType::Takeaway, 1);

        $estimate = app(WaitEstimateService::class);
        $dineSnapshot = $estimate->snapshot(QueueType::DineIn, $dineTarget);
        $this->assertSame(2, $dineSnapshot['ahead']);
        $this->assertSame(8, $dineSnapshot['people_ahead']);
        $this->assertSame(20, $dineSnapshot['estimate_minutes']);
        $this->assertSame(15, $dineSnapshot['estimate_min']);
        $this->assertSame(25, $dineSnapshot['estimate_max']);
        $this->assertSame('seed', $dineSnapshot['estimate_source']);

        $takeSnapshot = $estimate->snapshot(QueueType::Takeaway, $takeTarget);
        $this->assertSame(2, $takeSnapshot['ahead']);
        $this->assertSame(10, $takeSnapshot['people_ahead']);
        $this->assertSame(10, $takeSnapshot['estimate_minutes']);
        $this->assertSame(10, $takeSnapshot['estimate_min']);
        $this->assertSame(10, $takeSnapshot['estimate_max']);
        $this->assertSame('seed', $takeSnapshot['estimate_source']);

        $this->get('/')->assertOk()->assertSee('sedang menunggu · 10 orang')->assertSee('20–30 menit')->assertDontSee('@if', false);
        $this->get('/tiket/'.$dineToken)->assertOk()->assertSee('8')->assertSee('15–25 mnt');
        $this->get('/tiket/'.$takeToken)->assertOk()->assertSee('± 10 mnt');
        $this->get('/tiket/'.$dineToken.'/status')->assertOk()
            ->assertJsonPath('snapshot.people_ahead', 8)
            ->assertJsonPath('snapshot.estimate_min', 15)
            ->assertJsonPath('snapshot.estimate_max', 25)
            ->assertJsonMissingPath('customer_name');
    }

    public function test_dine_in_calculates_dynamic_ewma_per_person_using_previous_party_size(): void
    {
        $this->freezeTime();
        // Intervals: (40-30)/2 = 5.0, (30-18)/4 = 3.0, (18-6)/3 = 4.0
        // EWMA: 5.0 -> 0.3*3 + 0.7*5 = 4.4 -> 0.3*4 + 0.7*4.4 = 4.28 min/person
        $this->recordCompleted(QueueType::DineIn, 2, 40, 35);
        $this->recordCompleted(QueueType::DineIn, 4, 30, 24);
        $this->recordCompleted(QueueType::DineIn, 3, 18, 12);
        $this->recordCompleted(QueueType::DineIn, 2, 6, 2);

        $this->issue(QueueType::DineIn, 2);
        $this->issue(QueueType::DineIn, 3);
        [$target] = $this->issue(QueueType::DineIn, 4);

        // 5 people ahead * 4.28 = 21.4 -> 0.8*21.4=17.12 (15), 1.2*21.4=25.68 (25)
        $snapshot = app(WaitEstimateService::class)->snapshot(QueueType::DineIn, $target);
        $this->assertSame('dynamic', $snapshot['estimate_source']);
        $this->assertSame(5, $snapshot['people_ahead']);
        $this->assertSame(21, $snapshot['estimate_minutes']);
        $this->assertSame(15, $snapshot['estimate_min']);
        $this->assertSame(25, $snapshot['estimate_max']);
    }

    public function test_takeaway_calculates_dynamic_ewma_per_ticket_ignoring_party_size(): void
    {
        $this->freezeTime();
        // Intervals: 30-22 = 8, 22-10 = 12 -> EWMA: 0.3*12 + 0.7*8 = 9.2 min/ticket
        $this->recordCompleted(QueueType::Takeaway, 5, 30, 25);
        $this->recordCompleted(QueueType::Takeaway, 1, 22, 16);
        $this->recordCompleted(QueueType::Takeaway, 4, 10, 5);

        $this->issue(QueueType::Takeaway, 8);
        $this->issue(QueueType::Takeaway, 6);
        [$target] = $this->issue(QueueType::Takeaway, 1);

        // 2 tickets ahead * 9.2 = 18.4 -> 0.8*18.4=14.72 (15), 1.2*18.4=22.08 (20)
        $snapshot = app(WaitEstimateService::class)->snapshot(QueueType::Takeaway, $target);
        $this->assertSame('dynamic', $snapshot['estimate_source']);
        $this->assertSame(2, $snapshot['ahead']);
        $this->assertSame(18, $snapshot['estimate_minutes']);
        $this->assertSame(15, $snapshot['estimate_min']);
        $this->assertSame(20, $snapshot['estimate_max']);
    }

    public function test_samples_exclude_cancelled_skipped_and_old_tickets_and_cap_at_ten(): void
    {
        $this->freezeTime();
        // Outside 60-minute completion window (should be ignored).
        $this->recordCompleted(QueueType::DineIn, 2, 120, 65);
        $this->recordCompleted(QueueType::DineIn, 2, 100, 61);

        // A legacy cancellation and a distinct Skipped ticket should both be ignored.
        [$legacySkip] = $this->issue(QueueType::DineIn, 2);
        $legacySkip->update([
            'status' => TicketStatus::Cancelled,
            'cancellation_reason' => 'skipped',
            'called_at' => now()->subMinutes(30),
            'cancelled_at' => now()->subMinutes(15),
        ]);
        [$skipped] = $this->issue(QueueType::DineIn, 2);
        $skipped->update([
            'status' => TicketStatus::Skipped,
            'called_at' => now()->subMinutes(25),
            'arrival_deadline' => now()->subMinutes(10),
        ]);

        // Only 2 completed tickets inside 60 min -> falls back to seed (null => unavailable).
        $this->recordCompleted(QueueType::DineIn, 2, 20, 10);
        $this->recordCompleted(QueueType::DineIn, 2, 10, 5);
        [$waiting] = $this->issue(QueueType::DineIn, 2);

        $estimate = app(WaitEstimateService::class);
        $this->assertNull($estimate->snapshot(QueueType::DineIn, $waiting)['estimate_minutes']);
        $this->assertNull($estimate->snapshot(QueueType::DineIn, $waiting)['estimate_source']);

        // Add an older in-window sample (50 min ago) plus 10 newer completed tickets
        // every 2 minutes so the 11th sample is pushed outside the 10-ticket cap.
        $this->recordCompleted(QueueType::Takeaway, 1, 50, 45);
        for ($i = 0; $i < 10; $i++) {
            $called = 20 - ($i * 2);
            $this->recordCompleted(QueueType::Takeaway, 1, $called, max(1, $called - 1));
        }
        $this->issue(QueueType::Takeaway, 1);
        [$takeWaiting] = $this->issue(QueueType::Takeaway, 1);
        $takeSnapshot = $estimate->snapshot(QueueType::Takeaway, $takeWaiting);
        $this->assertSame('dynamic', $takeSnapshot['estimate_source']);
        $this->assertSame(2, $takeSnapshot['estimate_minutes']);
    }

    public function test_staff_can_configure_and_clear_per_service_seeds(): void
    {
        $this->post('/staf/pengaturan', ['dine_in_seed_minutes' => 3, 'takeaway_seed_minutes' => 4])
            ->assertRedirect(route('login'));

        $staff = User::factory()->create();
        $this->actingAs($staff);

        $this->postJson('/staf/pengaturan', ['dine_in_seed_minutes' => 0, 'takeaway_seed_minutes' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dine_in_seed_minutes', 'takeaway_seed_minutes']);

        $this->post('/staf/pengaturan', [
            'queue_type' => 'takeaway',
            'dine_in_seed_minutes' => '2.5',
            'takeaway_seed_minutes' => '4',
        ])->assertRedirect(route('staff.index', ['queue_type' => 'takeaway']));

        $settings = QueueSetting::findOrFail(1);
        $this->assertSame(2.5, $settings->dine_in_seed_minutes);
        $this->assertSame(4.0, $settings->takeaway_seed_minutes);

        $this->post('/staf/pengaturan', [
            'queue_type' => 'dine_in',
            'dine_in_seed_minutes' => null,
            'takeaway_seed_minutes' => null,
        ])->assertRedirect(route('staff.index', ['queue_type' => 'dine_in']));

        $settings->refresh();
        $this->assertNull($settings->dine_in_seed_minutes);
        $this->assertNull($settings->takeaway_seed_minutes);
    }

    public function test_seed_migration_adds_and_removes_columns_without_touching_existing_data(): void
    {
        $originalConnection = DB::getDefaultConnection();
        config(['database.connections.eta_migration_testing' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('eta_migration_testing');
        app()->forgetInstance('db.schema');
        Schema::clearResolvedInstance('db.schema');

        try {
            Schema::create('users', fn (Blueprint $table) => $table->id());
            (require database_path('migrations/2026_11_01_000001_create_queue_tables.php'))->up();
            (require database_path('migrations/2026_11_17_000001_add_queue_types.php'))->up();
            (require database_path('migrations/2026_11_18_000001_add_customer_queue_options.php'))->up();
            (require database_path('migrations/2026_11_18_000002_add_auto_call_settings.php'))->up();
            DB::table('queue_settings')->where('id', 1)->update(['next_number' => 12]);

            $migration = require database_path('migrations/2026_11_25_000001_add_service_estimate_seeds.php');
            $migration->up();

            $this->assertTrue(Schema::hasColumns('queue_settings', ['dine_in_seed_minutes', 'takeaway_seed_minutes']));
            $this->assertSame(12, QueueSetting::findOrFail(1)->next_number);
            $this->assertNull(QueueSetting::findOrFail(1)->dine_in_seed_minutes);

            $migration->down();
            $this->assertFalse(Schema::hasColumn('queue_settings', 'dine_in_seed_minutes'));
            $this->assertFalse(Schema::hasColumn('queue_settings', 'takeaway_seed_minutes'));
            $this->assertSame(12, QueueSetting::findOrFail(1)->next_number);
        } finally {
            DB::purge('eta_migration_testing');
            DB::setDefaultConnection($originalConnection);
            app()->forgetInstance('db.schema');
            Schema::clearResolvedInstance('db.schema');
        }
    }
}
