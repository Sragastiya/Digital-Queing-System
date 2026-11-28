<?php

namespace Tests\Feature;

use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueEvent;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Models\User;
use App\Services\QueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class LateArrivalTest extends TestCase
{
    use RefreshDatabase;

    private function issue(QueueType $type): array
    {
        $token = bin2hex(random_bytes(32));
        $ticket = app(QueueService::class)->issue([
            'queue_type' => $type->value,
            'customer_name' => 'Pelanggan uji',
            'party_size' => 2,
        ], $token, (string) Str::uuid());

        return [$ticket, $token];
    }

    private function actionData(QueueTicket $ticket): array
    {
        return ['queue_type' => $ticket->queue_type->value, 'operation_id' => (string) Str::uuid()];
    }

    public function test_extension_starts_when_granted_and_cannot_be_granted_twice(): void
    {
        $this->freezeSecond();
        [, $token] = $this->issue(QueueType::DineIn);
        $staff = User::factory()->create();
        $called = app(QueueService::class)->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn);
        $originalCall = $called->called_at;
        $originalDeadline = $called->arrival_deadline;
        $this->assertSame(15, (int) $originalCall->diffInMinutes($originalDeadline));

        $this->actingAs($staff);
        $url = route('staff.transition', [$called, 'extend']);
        $data = $this->actionData($called);
        $this->travelTo($originalDeadline->subSecond());
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertEquals($originalDeadline, $called->fresh()->arrival_deadline);

        $this->travelTo($originalDeadline->addMinutes(4));
        $deadline = now()->toImmutable()->addMinutes(15);
        $this->post($url, $data)->assertRedirect();
        $this->assertEquals($deadline, $called->fresh()->arrival_deadline);
        $this->assertEquals($originalCall, $called->fresh()->called_at);
        $this->get('/tiket/'.$token.'/status')->assertOk()
            ->assertJsonPath('status', 'called')->assertJsonPath('deadline', $deadline->toIso8601String());
        $this->assertDatabaseHas('queue_events', [
            'queue_ticket_id' => $called->id, 'operation_id' => $data['operation_id'], 'user_id' => $staff->id,
            'action' => 'extend', 'from_status' => 'called', 'to_status' => 'called', 'actor' => 'staff',
        ]);

        $this->travelTo($deadline);
        $this->post($url, $data)->assertRedirect();
        $this->postJson($url, $this->actionData($called))->assertUnprocessable();
        $this->assertEquals($deadline, $called->fresh()->arrival_deadline);
        $this->assertSame(1, $called->events()->where('action', 'extend')->count());
    }

    public function test_stale_skip_is_rejected_after_extension_and_skip_remains_manual_at_new_deadline(): void
    {
        $this->freezeSecond();
        [$ticket, $token] = $this->issue(QueueType::DineIn);
        [$waiting] = $this->issue(QueueType::DineIn);
        [$otherService] = $this->issue(QueueType::Takeaway);
        QueueSetting::findOrFail(1)->update(['auto_call_dine_in' => true]);
        $staff = User::factory()->create();
        $called = app(QueueService::class)->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn);
        $this->assertSame($ticket->id, $called->id);

        $this->actingAs($staff);
        $this->travelTo($called->arrival_deadline);
        $this->get('/staf')->assertOk()
            ->assertSee(route('staff.transition', [$called, 'extend']), false)
            ->assertSee(route('staff.transition', [$called, 'skip']), false);
        $skipUrl = route('staff.transition', [$called, 'skip']);
        $skipData = $this->actionData($called);
        $this->post(route('staff.transition', [$called, 'extend']), $this->actionData($called))->assertRedirect();
        $this->postJson($skipUrl, $skipData)->assertUnprocessable();
        $this->assertSame(TicketStatus::Called, $called->fresh()->status);
        $this->assertFalse(QueueEvent::where('operation_id', $skipData['operation_id'])->exists());

        $this->travelTo($called->fresh()->arrival_deadline);
        $this->get('/staf')->assertOk()
            ->assertDontSee(route('staff.transition', [$called, 'extend']), false)
            ->assertSee($skipUrl, false);
        $this->post($skipUrl, $skipData)->assertRedirect();
        $this->post($skipUrl, $skipData)->assertRedirect();
        $this->assertSame(TicketStatus::Skipped, $called->fresh()->status);
        $this->assertSame(1, $called->events()->where('action', 'skip')->count());
        $this->assertSame(TicketStatus::Waiting, $waiting->fresh()->status);
        $this->assertSame(TicketStatus::Waiting, $otherService->fresh()->status);
        $this->assertFalse(QueueEvent::where('action', 'auto_call')->exists());
        $this->get('/staf/status')->assertOk()->assertJsonPath('latest_cancellation_id', null);

        $this->get('/tiket/'.$token)->assertOk()->assertSee('Nomor Anda dilewati')->assertSee('Ambil nomor baru')
            ->assertDontSee('Ubah atau batalkan antrean');
        $this->get('/tiket/'.$token.'/status')->assertJsonPath('status', 'skipped')->assertJsonPath('label', 'Dilewati');
        $this->get('/staf?status=skipped')->assertOk()->assertSee($called->displayNumber())
            ->assertViewHas('tickets', fn ($tickets) => $tickets->pluck('id')->all() === [$called->id])
            ->assertViewHas('nextWaiting', fn ($nextWaiting) => $nextWaiting?->id === $waiting->id);

        $this->postJson(route('staff.transition', [$called, 'arrive']), $this->actionData($called))->assertUnprocessable();
        [$newTicket] = $this->issue(QueueType::DineIn);
        $this->assertGreaterThan($waiting->queue_order, $newTicket->queue_order);
        $this->assertSame($waiting->id, app(QueueService::class)->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn)->id);
    }

    public function test_f7_actions_require_staff_and_the_correct_service(): void
    {
        $this->freezeSecond();
        [$ticket] = $this->issue(QueueType::Takeaway);
        $staff = User::factory()->create();
        $called = app(QueueService::class)->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway);
        $this->assertSame($ticket->id, $called->id);
        [$waiting] = $this->issue(QueueType::Takeaway);
        $this->travelTo($called->arrival_deadline);
        $actions = ['skip', 'extend'];

        foreach ($actions as $action) {
            $this->post(route('staff.transition', [$called, $action]), $this->actionData($called))->assertRedirect(route('login'));
        }
        $this->actingAs($staff);
        foreach ($actions as $action) {
            $wrongService = array_replace($this->actionData($called), ['queue_type' => 'dine_in']);
            $this->postJson(route('staff.transition', [$called, $action]), $wrongService)
                ->assertUnprocessable()->assertJsonValidationErrors('queue_type');
            $this->postJson(route('staff.transition', [$waiting, $action]), $this->actionData($waiting))
                ->assertUnprocessable();
        }
        $this->assertEquals($called->arrival_deadline, $called->fresh()->arrival_deadline);
        $this->assertSame(TicketStatus::Called, $called->fresh()->status);
        $this->assertSame(2, $called->events()->count());
        $this->assertSame(TicketStatus::Waiting, $waiting->fresh()->status);
    }

    public function test_automatic_takeaway_call_uses_ten_minutes(): void
    {
        $this->freezeSecond();
        QueueSetting::findOrFail(1)->update(['auto_call_takeaway' => true]);
        [, $token] = $this->issue(QueueType::Takeaway);
        [$next] = $this->issue(QueueType::Takeaway);
        $staff = User::factory()->create();
        app(QueueService::class)->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway);

        $this->travel(2)->minutes();
        $this->post('/tiket/'.$token.'/batalkan', ['operation_id' => (string) Str::uuid(), 'reason' => 'other'])->assertRedirect();
        $next->refresh();
        $this->assertSame(TicketStatus::Called, $next->status);
        $this->assertEquals(now(), $next->called_at);
        $this->assertEquals(now()->addMinutes(10), $next->arrival_deadline);
    }

    public function test_staff_can_honor_a_cancellation_request_after_late_check_in(): void
    {
        $this->freezeSecond();
        [, $token] = $this->issue(QueueType::Takeaway);
        $staff = User::factory()->create();
        $called = app(QueueService::class)->callNext((string) Str::uuid(), $staff->id, QueueType::Takeaway);
        $this->travelTo($called->arrival_deadline->addMinute());
        $this->actingAs($staff)->post(route('staff.transition', [$called, 'arrive']), $this->actionData($called))->assertRedirect();

        $url = route('staff.transition', [$called, 'cancel']);
        $data = $this->actionData($called);
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post($url, $data + ['reason' => 'customer_request'])->assertRedirect();
        $cancelled = $called->fresh();
        $this->assertSame(TicketStatus::Cancelled, $cancelled->status);
        $this->assertSame('customer_request', $cancelled->cancellation_reason);
        $this->assertNotNull($cancelled->arrived_at);
        $this->get('/tiket/'.$token.'/status')->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('queue_events', [
            'queue_ticket_id' => $called->id, 'action' => 'cancel', 'actor' => 'staff',
            'reason' => 'customer_request', 'from_status' => 'arrived', 'to_status' => 'cancelled',
        ]);
    }

    public function test_legacy_skip_cancellations_can_be_replayed_but_not_created(): void
    {
        $this->freezeSecond();
        $staff = User::factory()->create();
        $this->actingAs($staff);
        foreach (['no_show', 'skipped'] as $reason) {
            [$legacy, $token] = $this->issue(QueueType::DineIn);
            $data = $this->actionData($legacy);
            $legacy->update(['status' => TicketStatus::Cancelled, 'cancellation_reason' => $reason, 'cancelled_at' => now()]);
            $legacy->events()->create([
                'action' => 'cancel', 'actor' => 'staff', 'user_id' => $staff->id, 'queue_type' => $legacy->queue_type,
                'operation_id' => $data['operation_id'], 'reason' => $reason, 'from_status' => 'called', 'to_status' => 'cancelled',
            ]);
            $this->post(route('staff.transition', [$legacy, 'cancel']), $data + ['reason' => $reason])->assertRedirect();
            $this->assertSame(1, $legacy->events()->where('action', 'cancel')->count());
            $this->get('/tiket/'.$token)->assertOk()->assertSee('Antrean telah dibatalkan')
                ->assertSee($reason === 'no_show' ? 'batas hadir terlewati' : 'Staf melewati nomor ini.');
        }

        $this->issue(QueueType::DineIn);
        $called = app(QueueService::class)->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn);
        $this->travelTo($called->arrival_deadline);
        foreach (['no_show', 'skipped'] as $reason) {
            $this->postJson(route('staff.transition', [$called, 'cancel']), $this->actionData($called) + ['reason' => $reason])
                ->assertUnprocessable();
        }
        $this->assertSame(TicketStatus::Called, $called->fresh()->status);
    }
}
