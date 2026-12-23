<?php

namespace Tests\Feature;

use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Models\User;
use App\Services\HourlySummaryService;
use App\Services\QueueService;
use App\Services\WaitEstimateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DemoSeederCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seed_populates_live_ewma_active_states_hourly_summary_and_syncs_counters(): void
    {
        $staff = User::factory()->create(['email' => 'keep-me@example.test']);

        $this->artisan('pbl:demo-seed')
            ->expectsOutputToContain('Data demo sintetis siap:')
            ->doesntExpectOutputToContain('/tiket/')
            ->assertExitCode(0);

        // Staff account preserved
        $this->assertTrue(User::where('email', 'keep-me@example.test')->exists());

        // Dynamic EWMA active for both services (positive rate, dynamic source)
        $settings = QueueSetting::findOrFail(1);
        $estimates = app(WaitEstimateService::class);
        $dineSnap = $estimates->snapshot(QueueType::DineIn, null, $settings);
        $takeSnap = $estimates->snapshot(QueueType::Takeaway, null, $settings);

        $this->assertSame('dynamic', $dineSnap['estimate_source']);
        $this->assertSame('dynamic', $takeSnap['estimate_source']);
        $this->assertGreaterThan(0, $dineSnap['estimate_minutes']);
        $this->assertGreaterThan(0, $takeSnap['estimate_minutes']);

        // Active demo states exist: Arrived, overdue Called, Waiting, Skipped, customer-cancelled Called
        $this->assertTrue(QueueTicket::where('queue_type', QueueType::DineIn)->where('status', TicketStatus::Arrived)->exists());
        $this->assertTrue(QueueTicket::where('queue_type', QueueType::DineIn)->where('status', TicketStatus::Called)->where('arrival_deadline', '<', now())->exists());
        $this->assertSame(3, QueueTicket::where('queue_type', QueueType::DineIn)->where('status', TicketStatus::Waiting)->count());
        $this->assertSame(2, QueueTicket::where('queue_type', QueueType::Takeaway)->where('status', TicketStatus::Waiting)->count());
        $this->assertTrue(QueueTicket::where('status', TicketStatus::Skipped)->exists());
        $this->assertTrue(QueueTicket::where('status', TicketStatus::Cancelled)->exists());

        // F11 hourly summary has non-empty buckets for today (WITA)
        $todayWita = now()->timezone(HourlySummaryService::TIMEZONE)->format('Y-m-d');
        $summary = app(HourlySummaryService::class)->forDate($todayWita);
        $this->assertGreaterThan(0, $summary['totals']['total']);

        // Counters are synced so live registrations continue cleanly without collision
        $queue = app(QueueService::class);
        $nextM = $queue->issue(['queue_type' => 'dine_in', 'customer_name' => 'Live M', 'party_size' => 2], bin2hex(random_bytes(32)), (string) Str::uuid());
        $nextB = $queue->issue(['queue_type' => 'takeaway', 'customer_name' => 'Live B', 'party_size' => 1], bin2hex(random_bytes(32)), (string) Str::uuid());
        $this->assertStringStartsWith('M-', $nextM->displayNumber());
        $this->assertStringStartsWith('B-', $nextB->displayNumber());

        // Staff dashboard renders cleanly with D05 notice (ticket number) and seeded waiting queue
        $cancelledTicket = QueueTicket::where('status', TicketStatus::Cancelled)->firstOrFail();
        $this->actingAs($staff)->get('/staf')
            ->assertOk()
            ->assertSee($cancelledTicket->displayNumber())
            ->assertSee('Keluarga Kuta Demo');
    }

    public function test_demo_seed_refuses_overwrite_without_fresh_and_resets_with_fresh(): void
    {
        $staff = User::factory()->create(['email' => 'still-here@example.test']);

        $this->artisan('pbl:demo-seed')->assertExitCode(0);
        $this->artisan('pbl:demo-seed')
            ->expectsOutputToContain('Gunakan --fresh')
            ->assertExitCode(1);

        $this->artisan('pbl:demo-seed', ['--fresh' => true])->assertExitCode(0);
        $this->assertTrue(User::where('email', 'still-here@example.test')->exists());
    }

    public function test_demo_seed_is_blocked_in_production_environment(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('pbl:demo-seed', ['--fresh' => true])
            ->expectsOutputToContain('production')
            ->assertExitCode(1);
        $this->assertSame(0, QueueTicket::count());
    }
}
