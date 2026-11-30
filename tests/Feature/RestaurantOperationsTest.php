<?php

namespace Tests\Feature;

use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueEvent;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Models\User;
use App\Services\QueueService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestaurantOperationsTest extends TestCase
{
    use RefreshDatabase;

    private const MODE_URL = '/staf/operasional/status';

    private const HOURS_URL = '/staf/operasional/jam';

    private function registration(QueueType $type, int $partySize = 2): array
    {
        return [
            'queue_type' => $type->value,
            'customer_name' => 'Pelanggan uji operasional',
            'party_size' => $partySize,
            'operation_id' => (string) Str::uuid(),
            'access_token' => bin2hex(random_bytes(32)),
        ];
    }

    private function issue(QueueType $type, int $partySize = 2): array
    {
        $data = $this->registration($type, $partySize);
        $ticket = app(QueueService::class)->issue($data, $data['access_token'], $data['operation_id']);

        return [$ticket, '/tiket/'.$data['access_token']];
    }

    private function actionData(QueueType $type): array
    {
        return ['queue_type' => $type->value, 'operation_id' => (string) Str::uuid()];
    }

    private function travelToRestaurantTime(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Makassar')->utc());
    }

    public function test_full_pause_freezes_f7_and_only_in_progress_service_can_continue(): void
    {
        $start = CarbonImmutable::parse('2026-11-27 11:00:00', 'UTC');
        $pauseTime = $start->addMinutes(10);
        $this->travelTo($start);
        $staff = User::factory()->create();
        $dineIn = QueueType::DineIn;
        $takeaway = QueueType::Takeaway;
        $queue = app(QueueService::class);
        QueueSetting::findOrFail(1)->update(['auto_call_dine_in' => true, 'dine_in_seed_minutes' => 3]);

        [$called, $calledUrl] = $this->issue($dineIn);
        [$cancelling, $cancellingUrl] = $this->issue($dineIn);
        [$arrived] = $this->issue($dineIn);
        [$waiting, $waitingUrl] = $this->issue($dineIn);
        [$follower, $followerUrl] = $this->issue($dineIn);
        [$overdue] = $this->issue($takeaway);
        [$takeawayWaiting] = $this->issue($takeaway);

        foreach ([$called, $cancelling, $arrived, $overdue] as $ticket) {
            $queue->callNext((string) Str::uuid(), $staff->id, $ticket->queue_type);
            $ticket->refresh();
            $this->assertSame(TicketStatus::Called, $ticket->status);
        }
        $queue->transition($arrived, 'arrive', (string) Str::uuid(), $staff->id);
        $this->getJson($followerUrl.'/status')->assertJsonPath('snapshot.estimate_minutes', 6);

        $this->travelTo($pauseTime);
        $this->actingAs($staff)->post(self::MODE_URL, ['mode' => 'paused', 'version' => 0, 'reason' => 'short_disruption'])->assertRedirect();
        $this->getJson('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.status', 'paused')->assertJsonPath('services.dine_in.blocked', true)
            ->assertJsonPath('services.takeaway.status', 'paused')->assertJsonPath('services.takeaway.blocked', true);
        $this->getJson($calledUrl.'/status')->assertOk()
            ->assertJsonPath('status', 'called')
            ->assertJsonPath('operation_mode', 'paused')
            ->assertJsonPath('paused_at', $pauseTime->toIso8601String());
        $this->getJson($followerUrl.'/status')->assertOk()
            ->assertJsonPath('status', 'waiting')
            ->assertJsonPath('snapshot.estimate_minutes', null)
            ->assertJsonPath('snapshot.estimate_min', null)
            ->assertJsonPath('snapshot.estimate_max', null);

        $this->postJson('/antrean', $this->registration($dineIn))->assertUnprocessable();
        $this->postJson('/staf/tambah', $this->registration($takeaway))->assertUnprocessable();
        $this->postJson('/staf/panggil', $this->actionData($dineIn))->assertUnprocessable();
        $this->postJson('/staf/panggil', $this->actionData($takeaway))->assertUnprocessable();
        $this->postJson(route('staff.transition', [$called, 'arrive']), $this->actionData($dineIn))->assertUnprocessable();
        foreach (['skip', 'extend'] as $action) {
            $this->postJson(route('staff.transition', [$overdue, $action]), $this->actionData($takeaway))->assertUnprocessable();
        }
        $this->postJson($waitingUrl.'/beri-giliran', $this->actionData($dineIn))->assertUnprocessable();
        $this->postJson($waitingUrl.'/ubah-layanan', $this->actionData($takeaway))->assertUnprocessable();
        $this->assertSame(TicketStatus::Waiting, $waiting->fresh()->status);
        $this->assertSame(TicketStatus::Waiting, $follower->fresh()->status);
        $this->assertSame(TicketStatus::Waiting, $takeawayWaiting->fresh()->status);
        $this->assertSame(7, QueueTicket::count());

        $this->post(route('staff.transition', [$arrived, 'complete']), $this->actionData($dineIn))->assertRedirect();
        $this->assertSame(TicketStatus::Completed, $arrived->fresh()->status);
        $cancelData = ['operation_id' => (string) Str::uuid(), 'reason' => 'other'];
        $this->post($cancellingUrl.'/batalkan', $cancelData)->assertRedirect();
        $this->assertSame(TicketStatus::Cancelled, $cancelling->fresh()->status);
        $cancelEvent = QueueEvent::where('operation_id', $cancelData['operation_id'])->firstOrFail();
        $this->assertNull($cancelEvent->related_ticket_id);
        $this->getJson('/staf/status')->assertOk()->assertJsonPath('latest_cancellation_id', $cancelEvent->id);

        $this->travelTo($pauseTime->addMinutes(45));
        $this->getJson($calledUrl.'/status')->assertOk()->assertJsonPath('paused_at', $pauseTime->toIso8601String());
        $this->post(self::MODE_URL, ['mode' => 'open', 'version' => 1])->assertRedirect();
        $this->assertEquals($called->arrival_deadline->addMinutes(45), $called->fresh()->arrival_deadline);
        $this->assertEquals($overdue->arrival_deadline, $overdue->fresh()->arrival_deadline);
        $this->assertEquals($called->called_at, $called->fresh()->called_at);
        $this->assertSame(TicketStatus::Waiting, $waiting->fresh()->status);
        $this->assertFalse(QueueEvent::where('action', 'auto_call')->exists());
        $this->getJson($calledUrl.'/status')->assertOk()
            ->assertJsonPath('operation_mode', 'open')
            ->assertJsonPath('paused_at', null)
            ->assertJsonPath('deadline', $called->fresh()->arrival_deadline->toIso8601String());
        $this->getJson($followerUrl.'/status')->assertOk()->assertJsonPath('snapshot.estimate_minutes', 6);

        $this->post(route('staff.transition', [$overdue, 'skip']), $this->actionData($takeaway))->assertRedirect();
        $this->post(route('staff.transition', [$called, 'arrive']), $this->actionData($dineIn))->assertRedirect();
        $this->assertSame(TicketStatus::Skipped, $overdue->fresh()->status);
        $this->assertSame(TicketStatus::Arrived, $called->fresh()->status);
    }

    public function test_close_cancels_waiting_and_called_once_and_reopen_preserves_their_history(): void
    {
        $this->freezeSecond();
        $staff = User::factory()->create();
        $queue = app(QueueService::class);
        $dineIn = QueueType::DineIn;
        $takeaway = QueueType::Takeaway;
        [$arrived] = $this->issue($dineIn);
        [$dineCalled] = $this->issue($dineIn);
        [$dineWaiting] = $this->issue($dineIn);
        [$existingCancelled] = $this->issue($dineIn);
        [$takeawayCalled] = $this->issue($takeaway);
        $originalForm = $this->registration($takeaway);
        $this->post('/antrean', $originalForm)->assertRedirect('/tiket/'.$originalForm['access_token']);
        $takeawayWaiting = QueueTicket::latest('id')->firstOrFail();

        $queue->callNext((string) Str::uuid(), $staff->id, $dineIn);
        $queue->transition($arrived, 'arrive', (string) Str::uuid(), $staff->id);
        $queue->callNext((string) Str::uuid(), $staff->id, $dineIn);
        $queue->callNext((string) Str::uuid(), $staff->id, $takeaway);
        $queue->transition($existingCancelled, 'cancel', (string) Str::uuid(), null, 'other');

        $close = ['mode' => 'closed', 'version' => 0, 'reason' => 'closing_time'];
        $this->post(self::MODE_URL, $close)->assertRedirect(route('login'));
        $this->actingAs($staff)->post(self::MODE_URL, $close)->assertRedirect();
        $this->postJson(self::MODE_URL, $close)->assertUnprocessable();
        $this->getJson('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.status', 'closed')->assertJsonPath('services.dine_in.blocked', true)
            ->assertJsonPath('services.takeaway.status', 'closed')->assertJsonPath('services.takeaway.blocked', true);

        foreach ([$dineCalled, $dineWaiting, $takeawayCalled, $takeawayWaiting] as $ticket) {
            $ticket->refresh();
            $this->assertSame(TicketStatus::Cancelled, $ticket->status);
            $this->assertSame('restaurant_closed', $ticket->cancellation_reason);
            $this->assertNotNull($ticket->cancelled_at);
            $this->assertDatabaseHas('queue_events', [
                'queue_ticket_id' => $ticket->id,
                'queue_type' => $ticket->queue_type->value,
                'action' => 'close_cancel',
                'user_id' => $staff->id,
                'reason' => 'restaurant_closed',
                'to_status' => 'cancelled',
            ]);
        }
        $this->assertSame(4, QueueEvent::where('action', 'close_cancel')->count());
        $this->assertSame('other', $existingCancelled->fresh()->cancellation_reason);
        $this->assertSame(TicketStatus::Arrived, $arrived->fresh()->status);
        $this->postJson('/antrean', $this->registration($dineIn))->assertUnprocessable();
        $this->postJson('/staf/panggil', $this->actionData($dineIn))->assertUnprocessable();
        $this->post('/antrean', $originalForm)->assertRedirect('/tiket/'.$originalForm['access_token']);
        $this->post(route('staff.transition', [$arrived, 'complete']), $this->actionData($dineIn))->assertRedirect();
        $this->assertSame(TicketStatus::Completed, $arrived->fresh()->status);

        $this->post(self::MODE_URL, ['mode' => 'open', 'version' => 1])->assertRedirect();
        [$later] = $this->issue($takeaway);
        $this->postJson(self::MODE_URL, $close)->assertUnprocessable();
        $this->assertSame(TicketStatus::Waiting, $later->fresh()->status);
        $this->assertSame(TicketStatus::Cancelled, $takeawayWaiting->fresh()->status);
        $this->assertSame(4, QueueEvent::where('action', 'close_cancel')->count());
        $this->getJson('/antrean/status')->assertJsonPath('services.takeaway.status', 'open');
    }

    public function test_scheduled_cutoff_blocks_all_ticket_issuance_without_stop_or_cancellation(): void
    {
        $staff = User::factory()->create();
        $hours = ['registration_opens_at' => '09:00', 'restaurant_closes_at' => '22:00', 'registration_cutoff_minutes' => 45];
        $dineIn = QueueType::DineIn;
        $takeaway = QueueType::Takeaway;
        $this->travelToRestaurantTime('2026-11-27 21:14:59');

        $this->post(self::HOURS_URL, $hours)->assertRedirect(route('login'));
        $this->actingAs($staff)->postJson(self::HOURS_URL, array_replace($hours, ['registration_cutoff_minutes' => 29]))
            ->assertUnprocessable()->assertJsonValidationErrors('registration_cutoff_minutes');
        $this->post(self::HOURS_URL, $hours)->assertRedirect();
        $this->getJson('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.status', 'open')->assertJsonPath('services.takeaway.blocked', false);
        [$source, $ticketUrl] = $this->issue($dineIn);
        [$takeawayWaiting] = $this->issue($takeaway);

        $this->travelToRestaurantTime('2026-11-27 21:15:00');
        $this->getJson('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.status', 'closing_soon')->assertJsonPath('services.dine_in.blocked', true)
            ->assertJsonPath('services.takeaway.status', 'closing_soon')->assertJsonPath('services.takeaway.blocked', true);
        $this->postJson('/antrean', $this->registration($dineIn))->assertUnprocessable()->assertJsonValidationErrors('queue_type');
        $this->postJson('/staf/tambah', $this->registration($takeaway))->assertUnprocessable()->assertJsonValidationErrors('queue_type');
        $this->postJson($ticketUrl.'/ubah-layanan', $this->actionData($takeaway))->assertUnprocessable()->assertJsonValidationErrors('queue_type');
        $this->assertSame(TicketStatus::Waiting, $source->fresh()->status);
        $this->assertSame(2, QueueTicket::count());
        $this->post('/staf/panggil', $this->actionData($takeaway))->assertRedirect();
        $this->assertSame(TicketStatus::Called, $takeawayWaiting->fresh()->status);

        $this->travelToRestaurantTime('2026-11-27 22:00:00');
        $this->getJson('/antrean/status')->assertJsonPath('services.takeaway.status', 'outside_hours');
        $this->assertSame(TicketStatus::Waiting, $source->fresh()->status);
        $this->assertSame(TicketStatus::Called, $takeawayWaiting->fresh()->status);
        $this->assertFalse(QueueEvent::where('action', 'close_cancel')->exists());

        $this->travelToRestaurantTime('2026-11-28 09:00:00');
        $this->getJson('/antrean/status')->assertJsonPath('services.dine_in.status', 'open');
        $this->post('/antrean', $this->registration($dineIn))->assertRedirect();
    }

    public function test_overnight_schedule_uses_wita_and_staff_can_clear_it(): void
    {
        $this->actingAs(User::factory()->create())->post(self::HOURS_URL, [
            'registration_opens_at' => '18:00', 'restaurant_closes_at' => '02:00', 'registration_cutoff_minutes' => 60,
        ])->assertRedirect();

        foreach ([
            '2026-11-27 17:59:59' => 'outside_hours',
            '2026-11-27 18:00:00' => 'open',
            '2026-11-28 00:59:59' => 'open',
            '2026-11-28 01:00:00' => 'closing_soon',
            '2026-11-28 02:00:00' => 'outside_hours',
        ] as $time => $state) {
            $this->travelToRestaurantTime($time);
            $this->getJson('/antrean/status')->assertOk()->assertJsonPath('services.dine_in.status', $state);
        }

        $this->post(self::HOURS_URL, [
            'registration_opens_at' => '',
            'restaurant_closes_at' => '',
            'registration_cutoff_minutes' => '',
        ])->assertRedirect();
        $this->getJson('/antrean/status')->assertJsonPath('services.dine_in.status', 'open');
    }

    public function test_eta_cutoff_uses_unrounded_tail_eta_and_unknown_eta_falls_back_to_ticket_quota(): void
    {
        $start = CarbonImmutable::parse('2026-11-27 11:00:00', 'UTC');
        $this->travelTo($start);
        $staff = User::factory()->create();
        $queue = app(QueueService::class);
        $dineIn = QueueType::DineIn;
        $takeaway = QueueType::Takeaway;
        $settingsUrl = '/staf/pengaturan/kuota';

        // Equal inter-call intervals of 135 seconds for one-person parties produce a raw 2.25-minute ETA.
        foreach ([600, 465, 330] as $secondsAgo) {
            $this->travelTo($start->subSeconds($secondsAgo));
            [$ticket] = $this->issue($dineIn, 1);
            $queue->callNext((string) Str::uuid(), $staff->id, $dineIn);
            $queue->transition($ticket, 'arrive', (string) Str::uuid(), $staff->id);
            $queue->transition($ticket, 'complete', (string) Str::uuid(), $staff->id);
        }
        $this->travelTo($start);
        [$dineWaiting] = $this->issue($dineIn, 1);
        [$takeawayWaiting] = $this->issue($takeaway, 8);

        $this->actingAs($staff);
        $this->post($settingsUrl, ['queue_type' => 'dine_in', 'active_ticket_quota' => '', 'max_eta_minutes' => 2])->assertRedirect();
        $this->post($settingsUrl, ['queue_type' => 'takeaway', 'active_ticket_quota' => 2, 'max_eta_minutes' => 1])->assertRedirect();
        $this->get('/')->assertOk()->assertViewHas('snapshots', fn ($snapshots) => $snapshots['dine_in']['estimate_minutes'] === 2
            && $snapshots['takeaway']['estimate_minutes'] === null);
        $this->getJson('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.status', 'eta_limit')->assertJsonPath('services.dine_in.blocked', true)
            ->assertJsonPath('services.takeaway.status', 'open')->assertJsonPath('services.takeaway.blocked', false);
        $this->postJson('/antrean', $this->registration($dineIn))->assertUnprocessable()->assertJsonValidationErrors('queue_type');
        $this->post('/antrean', $this->registration($takeaway))->assertRedirect();
        $this->getJson('/antrean/status')->assertJsonPath('services.takeaway.status', 'full');

        $this->post($settingsUrl, ['queue_type' => 'dine_in', 'active_ticket_quota' => 5])->assertRedirect();
        $this->getJson('/antrean/status')
            ->assertJsonPath('services.dine_in.status', 'eta_limit')
            ->assertJsonPath('services.dine_in.quota', 5);
        $this->post('/staf/panggil', $this->actionData($dineIn))->assertRedirect();
        $this->assertSame(TicketStatus::Called, $dineWaiting->fresh()->status);
        $this->getJson('/antrean/status')->assertJsonPath('services.dine_in.status', 'open');

        QueueSetting::findOrFail(1)->update(['takeaway_seed_minutes' => 4]);
        $this->post($settingsUrl, ['queue_type' => 'takeaway', 'active_ticket_quota' => '', 'max_eta_minutes' => 4])->assertRedirect();
        $this->getJson('/antrean/status')->assertJsonPath('services.takeaway.status', 'eta_limit');
        $this->post('/staf/panggil', $this->actionData($takeaway))->assertRedirect();
        $this->assertSame(TicketStatus::Called, $takeawayWaiting->fresh()->status);
        // The remaining party contributes one takeaway ticket, so exactly four minutes is still admissible.
        $this->getJson('/antrean/status')->assertJsonPath('services.takeaway.status', 'open');
        $this->post('/antrean', $this->registration($takeaway))->assertRedirect();
        $this->getJson('/antrean/status')->assertJsonPath('services.takeaway.status', 'eta_limit');

        $this->post($settingsUrl, ['queue_type' => 'takeaway', 'active_ticket_quota' => '', 'max_eta_minutes' => ''])->assertRedirect();
        $this->getJson('/antrean/status')->assertJsonPath('services.takeaway.status', 'open');
    }
}
