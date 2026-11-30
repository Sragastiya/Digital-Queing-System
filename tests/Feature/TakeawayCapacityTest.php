<?php

namespace Tests\Feature;

use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueEvent;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Models\User;
use App\Services\QueueService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class TakeawayCapacityTest extends TestCase
{
    use RefreshDatabase;

    private function issue(QueueType $type, string $name = 'Pelanggan kapasitas'): QueueTicket
    {
        return app(QueueService::class)->issue([
            'queue_type' => $type->value,
            'customer_name' => $name,
            'party_size' => 2,
        ], bin2hex(random_bytes(32)), (string) Str::uuid());
    }

    public function test_only_staff_can_configure_and_clear_takeaway_capacity_and_default_is_unset(): void
    {
        $url = '/staf/pengaturan/kapasitas';
        $this->assertNull(QueueSetting::findOrFail(1)->takeawayProcessingCapacity());
        $this->post($url, ['takeaway_processing_capacity' => 3])->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create());

        $this->get('/staf/status?queue_type=takeaway')->assertOk()
            ->assertJsonPath('takeaway_capacity.available', true)
            ->assertJsonPath('takeaway_capacity.limit', null)
            ->assertJsonPath('takeaway_capacity.processing_count', 0)
            ->assertJsonPath('takeaway_capacity.full', false);

        foreach ([0, -1, 1.5, 'abc', 2147483648] as $invalid) {
            $this->postJson($url, ['takeaway_processing_capacity' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('takeaway_processing_capacity');
        }
        $this->postJson($url, ['queue_type' => 'other', 'takeaway_processing_capacity' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors('queue_type');

        $this->post($url, ['queue_type' => 'takeaway', 'takeaway_processing_capacity' => 3])
            ->assertRedirect(route('staff.index', ['queue_type' => 'takeaway']));
        $this->assertSame(3, QueueSetting::findOrFail(1)->takeawayProcessingCapacity());

        $this->get('/staf?queue_type=takeaway')->assertOk()
            ->assertViewHas('takeawayCapacity', fn (array $state) => $state['limit'] === 3 && $state['processing_count'] === 0 && $state['full'] === false);

        $this->post($url, ['queue_type' => 'takeaway', 'takeaway_processing_capacity' => ''])
            ->assertRedirect(route('staff.index', ['queue_type' => 'takeaway']));
        $this->assertNull(QueueSetting::findOrFail(1)->takeawayProcessingCapacity());
    }

    public function test_takeaway_capacity_counts_called_and_arrived_blocks_new_calls_and_leaves_dine_in_unaffected(): void
    {
        $this->freezeSecond();
        $t1 = $this->issue(QueueType::Takeaway, 'Take 1');
        $t2 = $this->issue(QueueType::Takeaway, 'Take 2');
        $t3 = $this->issue(QueueType::Takeaway, 'Take 3');
        $t4 = $this->issue(QueueType::Takeaway, 'Take 4');
        $d1 = $this->issue(QueueType::DineIn, 'Dine 1');
        $d2 = $this->issue(QueueType::DineIn, 'Dine 2');

        $staff = User::factory()->create();
        $this->actingAs($staff);
        $queue = app(QueueService::class);
        $queue->updateTakeawayProcessingCapacity(2);

        $firstCallOp = (string) Str::uuid();
        $this->post('/staf/panggil', ['queue_type' => 'takeaway', 'operation_id' => $firstCallOp, 'expected_ticket_id' => $t1->id])->assertRedirect();
        $this->post('/staf/panggil', ['queue_type' => 'takeaway', 'operation_id' => (string) Str::uuid(), 'expected_ticket_id' => $t2->id])->assertRedirect();
        // Move t1 to Arrived: processing count remains 2 (1 Arrived + 1 Called).
        $queue->transition($t1, 'arrive', (string) Str::uuid(), $staff->id);

        $this->get('/staf/status?queue_type=takeaway')->assertOk()
            ->assertJsonPath('takeaway_capacity.limit', 2)
            ->assertJsonPath('takeaway_capacity.processing_count', 2)
            ->assertJsonPath('takeaway_capacity.full', true);

        // Calling a third Takeaway ticket is rejected without recording an event.
        $blockedOp = (string) Str::uuid();
        $this->postJson('/staf/panggil', ['queue_type' => 'takeaway', 'operation_id' => $blockedOp, 'expected_ticket_id' => $t3->id])
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame(TicketStatus::Waiting, $t3->fresh()->status);
        $this->assertFalse(QueueEvent::where('operation_id', $blockedOp)->exists());

        // Exact replay of an already-completed call still succeeds even while capacity is full.
        $this->assertSame($t1->id, $queue->callNext($firstCallOp, $staff->id, QueueType::Takeaway, $t1->id)->id);

        // Dine-in calls are completely unaffected by Takeaway capacity.
        $this->post('/staf/panggil', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()])->assertRedirect();
        $this->post('/staf/panggil', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()])->assertRedirect();
        $this->assertSame(TicketStatus::Called, $d1->fresh()->status);
        $this->assertSame(TicketStatus::Called, $d2->fresh()->status);

        // Completing t1 frees a slot -> t3 can now be called.
        $queue->transition($t1->fresh(), 'complete', (string) Str::uuid(), $staff->id);
        $this->get('/staf/status?queue_type=takeaway')->assertOk()
            ->assertJsonPath('takeaway_capacity.processing_count', 1)
            ->assertJsonPath('takeaway_capacity.full', false);
        $this->post('/staf/panggil', ['queue_type' => 'takeaway', 'operation_id' => (string) Str::uuid(), 'expected_ticket_id' => $t3->id])->assertRedirect();
        $this->assertSame(TicketStatus::Called, $t3->fresh()->status);

        // Skipping an expired Called ticket frees a slot -> t4 can now be called.
        $this->travelTo($t2->fresh()->arrival_deadline);
        $queue->transition($t2->fresh(), 'skip', (string) Str::uuid(), $staff->id);
        $this->post('/staf/panggil', ['queue_type' => 'takeaway', 'operation_id' => (string) Str::uuid(), 'expected_ticket_id' => $t4->id])->assertRedirect();
        $this->assertSame(TicketStatus::Called, $t4->fresh()->status);

        // Cancelling a processing ticket also frees a slot.
        $queue->transition($t3->fresh(), 'cancel', (string) Str::uuid(), $staff->id, 'customer_request');
        $this->assertSame(1, $queue->takeawayProcessingCount());
    }

    public function test_auto_call_respects_takeaway_processing_capacity_on_customer_cancellation(): void
    {
        $t1 = $this->issue(QueueType::Takeaway, 'Take 1');
        $t2 = $this->issue(QueueType::Takeaway, 'Take 2');
        $t3 = $this->issue(QueueType::Takeaway, 'Take 3');
        $t4 = $this->issue(QueueType::Takeaway, 'Take 4');
        $t5 = $this->issue(QueueType::Takeaway, 'Take 5');

        $staff = User::factory()->create();
        $queue = app(QueueService::class);
        QueueSetting::findOrFail(1)->update(['auto_call_takeaway' => true]);

        // Call 3 tickets while unlimited, then lower capacity to 1 (currently 3 >= 1).
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway);
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway);
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway);
        $queue->updateTakeawayProcessingCapacity(1);

        // Customer cancels t1: remaining processing count is 2 (>= limit 1), so auto-call must NOT fire.
        $queue->transition($t1->fresh(), 'cancel', (string) Str::uuid(), null, 'plans_changed');
        $this->assertSame(TicketStatus::Cancelled, $t1->fresh()->status);
        $this->assertSame(TicketStatus::Waiting, $t4->fresh()->status);
        $this->assertSame(0, QueueEvent::where('action', 'auto_call')->count());

        // Raise capacity to 2: currently 2 processing (t2, t3). When customer cancels t2, count drops to 1 (< 2),
        // so auto-call fires once and calls t4 (bringing processing count back to 2).
        $queue->updateTakeawayProcessingCapacity(2);
        $queue->transition($t2->fresh(), 'cancel', (string) Str::uuid(), null, 'too_long');
        $this->assertSame(TicketStatus::Cancelled, $t2->fresh()->status);
        $this->assertSame(TicketStatus::Called, $t4->fresh()->status);
        $this->assertSame(TicketStatus::Waiting, $t5->fresh()->status);
        $this->assertSame(1, QueueEvent::where('action', 'auto_call')->count());
        $this->assertSame(2, $queue->takeawayProcessingCount());
    }

    public function test_takeaway_capacity_migration_up_and_down_preserves_existing_settings(): void
    {
        $originalConnection = DB::getDefaultConnection();
        $connection = 'takeaway_capacity_migration_testing';
        config(['database.connections.'.$connection => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge($connection);
        DB::setDefaultConnection($connection);
        app()->forgetInstance('db.schema');
        Schema::clearResolvedInstance('db.schema');

        try {
            Schema::create('users', fn (Blueprint $table) => $table->id());
            (require database_path('migrations/2026_11_01_000001_create_queue_tables.php'))->up();
            (require database_path('migrations/2026_11_17_000001_add_queue_types.php'))->up();
            (require database_path('migrations/2026_11_18_000001_add_customer_queue_options.php'))->up();
            DB::table('queue_settings')->where('id', 1)->update(['next_number' => 14]);

            $migration = require database_path('migrations/2026_11_30_000002_add_takeaway_processing_capacity.php');
            $migration->up();

            $this->assertTrue(Schema::hasColumn('queue_settings', 'takeaway_processing_capacity'));
            $this->assertNull(DB::table('queue_settings')->where('id', 1)->value('takeaway_processing_capacity'));
            $this->assertSame(14, (int) DB::table('queue_settings')->where('id', 1)->value('next_number'));

            $migration->down();
            $this->assertFalse(Schema::hasColumn('queue_settings', 'takeaway_processing_capacity'));
            $this->assertSame(14, (int) DB::table('queue_settings')->where('id', 1)->value('next_number'));
        } finally {
            DB::purge($connection);
            DB::setDefaultConnection($originalConnection);
            app()->forgetInstance('db.schema');
            Schema::clearResolvedInstance('db.schema');
        }
    }

    public function test_staff_dashboard_displays_takeaway_capacity_controls_indicator_and_disabled_call_state(): void
    {
        $staff = User::factory()->create();
        $queue = app(QueueService::class);
        $d1 = $this->issue(QueueType::DineIn, 'Dine 1');
        $t1 = $this->issue(QueueType::Takeaway, 'Take 1');
        $t2 = $this->issue(QueueType::Takeaway, 'Take 2');
        $t3 = $this->issue(QueueType::Takeaway, 'Take 3');

        $this->actingAs($staff);

        // Dine-in tab hides Takeaway capacity panel and indicator.
        $this->get('/staf?queue_type=dine_in')->assertOk()
            ->assertDontSee('Kapasitas layanan · Bawa Pulang')
            ->assertDontSee('takeaway_processing_capacity')
            ->assertDontSee('Sedang diproses:');

        // Takeaway tab with unset limit shows collapsed settings panel and no usage counter yet.
        $unsetResponse = $this->get('/staf?queue_type=takeaway')->assertOk()
            ->assertSee('Kapasitas layanan · Bawa Pulang')
            ->assertSee('action="'.route('staff.settings.capacity').'"', false)
            ->assertSee('name="takeaway_processing_capacity"', false)
            ->assertSee('aria-describedby="takeaway-capacity-help"', false)
            ->assertSee('data-loading-label="Menyimpan…"', false)
            ->assertDontSee('id="takeaway-capacity-status"', false)
            ->assertDontSee('Sedang diproses:');
        $this->assertDoesNotMatchRegularExpression('/<details class="settings-panel"\s+open\s*>\s*<summary>Kapasitas layanan/', $unsetResponse->getContent());
        $this->assertMatchesRegularExpression('/<button[^>]*aria-describedby="next-waiting"[^>]*>Panggil Bawa Pulang<\/button>/', $unsetResponse->getContent());
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*disabled[^>]*>Panggil Bawa Pulang<\/button>/', $unsetResponse->getContent());

        // Set limit = 2 and call 1 ticket -> shows 1/2 usage, button stays enabled.
        $queue->updateTakeawayProcessingCapacity(2);
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway, $t1->id);

        $partialResponse = $this->get('/staf?queue_type=takeaway')->assertOk()
            ->assertSee('Sedang diproses: 1 dari kapasitas 2 pesanan')
            ->assertSee('value="2"', false)
            ->assertDontSee('Kapasitas layanan Bawa Pulang sedang penuh.');
        $this->assertMatchesRegularExpression('/<button[^>]*aria-describedby="next-waiting takeaway-capacity-status"[^>]*>Panggil Bawa Pulang<\/button>/', $partialResponse->getContent());
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*disabled[^>]*>Panggil Bawa Pulang<\/button>/', $partialResponse->getContent());

        // Call 2nd ticket and mark 1st as Arrived -> 2/2 full: button disabled, helper note shown, Dine-in unaffected.
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway, $t2->id);
        $queue->transition($t1->fresh(), 'arrive', (string) Str::uuid(), $staff->id);

        $fullResponse = $this->get('/staf?queue_type=takeaway')->assertOk()
            ->assertSee('Sedang diproses: 2 dari kapasitas 2 pesanan')
            ->assertSee('Kapasitas layanan Bawa Pulang sedang penuh. Selesaikan atau lewati tiket aktif terlebih dahulu sebelum memanggil berikutnya.')
            ->assertSee('class="next-call-card is-capacity-full"', false);
        $this->assertMatchesRegularExpression(
            '/<button[^>]*aria-describedby="next-waiting takeaway-capacity-status next-call-note"[^>]*disabled[^>]*>Panggil Bawa Pulang<\/button>/',
            $fullResponse->getContent()
        );

        // Polling endpoint renders the same disabled state and capacity indicator.
        $pollHtml = $this->get('/staf/status?queue_type=takeaway')->assertOk()->json('html');
        $this->assertStringContainsString('Sedang diproses: 2 dari kapasitas 2 pesanan', $pollHtml);
        $this->assertStringContainsString('Kapasitas layanan Bawa Pulang sedang penuh.', $pollHtml);
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>Panggil Bawa Pulang<\/button>/', $pollHtml);

        // Dine-in tab remains unaffected even while Takeaway capacity is full.
        $dineInWhileFull = $this->get('/staf?queue_type=dine_in')->assertOk()
            ->assertDontSee('Sedang diproses:')
            ->assertDontSee('Kapasitas layanan Bawa Pulang sedang penuh.');
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*disabled[^>]*>Panggil Makan di Tempat<\/button>/', $dineInWhileFull->getContent());

        // Completing t1 frees a slot -> button re-enables and full note clears.
        $queue->transition($t1->fresh(), 'complete', (string) Str::uuid(), $staff->id);
        $afterFreeHtml = $this->get('/staf/status?queue_type=takeaway')->assertOk()->json('html');
        $this->assertStringContainsString('Sedang diproses: 1 dari kapasitas 2 pesanan', $afterFreeHtml);
        $this->assertStringNotContainsString('Kapasitas layanan Bawa Pulang sedang penuh.', $afterFreeHtml);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*disabled[^>]*>Panggil Bawa Pulang<\/button>/', $afterFreeHtml);

        // Submitting an invalid capacity auto-opens the settings panel with aria-invalid and error text.
        $this->from('/staf?queue_type=takeaway')
            ->followingRedirects()
            ->post(route('staff.settings.capacity'), [
                'queue_type' => 'takeaway',
                'takeaway_processing_capacity' => 0,
            ])
            ->assertOk()
            ->assertSee('id="takeaway-capacity-error"', false)
            ->assertSee('aria-describedby="takeaway-capacity-help takeaway-capacity-error"', false)
            ->assertSee('aria-invalid="true"', false)
            ->assertSee('Kapasitas layanan minimal 1 pesanan.');

        $errorHtml = $this->from('/staf?queue_type=takeaway')
            ->followingRedirects()
            ->post(route('staff.settings.capacity'), [
                'queue_type' => 'takeaway',
                'takeaway_processing_capacity' => 0,
            ])->getContent();
        $this->assertMatchesRegularExpression('/<details class="settings-panel"\s+open\s*>\s*<summary>Kapasitas layanan · Bawa Pulang<\/summary>/', $errorHtml);
    }
}
