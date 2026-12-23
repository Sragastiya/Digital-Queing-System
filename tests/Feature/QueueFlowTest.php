<?php

namespace Tests\Feature;

use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Models\User;
use App\Services\QueueService;
use App\Services\WaitEstimateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class QueueFlowTest extends TestCase
{
    use RefreshDatabase;

    private function issue(string $name = 'Pelanggan'): array
    {
        $token = bin2hex(random_bytes(32));
        $op = (string) Str::uuid();

        return [app(QueueService::class)->issue(['queue_type' => 'dine_in', 'customer_name' => $name, 'party_size' => 2], $token, $op), $token, $op];
    }

    private function staff(): User
    {
        return User::factory()->create();
    }

    public function test_customer_and_staff_complete_the_full_flow(): void
    {
        $this->get('/')->assertOk()->assertSee('Ambil nomor antrean');
        $this->get('/staf')->assertRedirect('/staf/masuk');
        $token = bin2hex(random_bytes(32));
        $this->post('/antrean', ['queue_type' => 'dine_in', 'customer_name' => 'Made', 'party_size' => 3, 'phone' => null, 'access_token' => $token, 'operation_id' => (string) Str::uuid()])->assertRedirect('/tiket/'.$token);
        $ticket = QueueTicket::firstOrFail();
        $this->assertNull($ticket->phone);
        $this->get('/tiket/'.$token)->assertOk()->assertSee('Made');
        $staff = $this->staff();
        $this->actingAs($staff)->post('/staf/panggil', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()])->assertRedirect();
        $this->assertSame(TicketStatus::Called, $ticket->fresh()->status);
        $this->get('/staf')->assertOk()->assertSee('Konfirmasi hadir');
        $this->post('/staf/tiket/'.$ticket->id.'/arrive', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()])->assertRedirect();
        $this->post('/staf/tiket/'.$ticket->id.'/complete', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()])->assertRedirect();
        $this->assertSame(TicketStatus::Completed, $ticket->fresh()->status);
        $this->assertSame(4, $ticket->events()->count());
        $this->get('/tiket/'.$token)->assertSee('Selamat menikmati!');
    }

    public function test_call_retries_and_multiple_pending_calls_preserve_fifo(): void
    {
        [$first] = $this->issue();
        [$second] = $this->issue();
        $staff = $this->staff();
        $queue = app(QueueService::class);
        $op = (string) Str::uuid();
        $this->assertSame($first->id, $queue->callNext($op, $staff->id, QueueType::DineIn)->id);
        $this->assertSame($first->id, $queue->callNext($op, $staff->id, QueueType::DineIn)->id);
        $this->assertSame($second->id, $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn)->id);
        $this->assertSame(2, QueueTicket::where('status', 'called')->count());
    }

    public function test_empty_call_retry_does_not_call_later_registration(): void
    {
        $staff = $this->staff();
        $queue = app(QueueService::class);
        $op = (string) Str::uuid();
        $this->assertNull($queue->callNext($op, $staff->id, QueueType::DineIn));
        [$ticket] = $this->issue();
        $this->assertNull($queue->callNext($op, $staff->id, QueueType::DineIn));
        $this->assertSame(TicketStatus::Waiting, $ticket->fresh()->status);
    }

    public function test_registration_replay_requires_the_same_token(): void
    {
        [$ticket,$token,$op] = $this->issue();
        $queue = app(QueueService::class);
        $this->assertSame($ticket->id, $queue->issue(['queue_type' => 'dine_in', 'customer_name' => 'Pelanggan', 'party_size' => 2], $token, $op)->id);
        $this->assertSame(1, QueueTicket::count());
        $this->expectException(ValidationException::class);
        $queue->issue(['queue_type' => 'dine_in', 'customer_name' => 'Other', 'party_size' => 2], bin2hex(random_bytes(32)), $op);
    }

    public function test_changed_cancel_reason_is_rejected_on_replay(): void
    {
        [$ticket] = $this->issue();
        $staff = $this->staff();
        $op = (string) Str::uuid();
        $queue = app(QueueService::class);
        $queue->transition($ticket, 'cancel', $op, $staff->id, 'staff');
        $this->expectException(ValidationException::class);
        $queue->transition($ticket, 'cancel', $op, $staff->id, 'customer_request');
    }

    public function test_waiting_position_excludes_called_and_cancelled_tickets(): void
    {
        [$a] = $this->issue();
        [$b] = $this->issue();
        [$c] = $this->issue();
        QueueSetting::find(1)->update(['dine_in_seed_minutes' => 4]);
        $estimate = app(WaitEstimateService::class);
        $this->assertSame(16, $estimate->snapshot(QueueType::DineIn, $c)['estimate_minutes']);
        $this->assertSame(15, $estimate->snapshot(QueueType::DineIn, $c)['estimate_min']);
        $this->assertSame(20, $estimate->snapshot(QueueType::DineIn, $c)['estimate_max']);
        $this->assertSame(4, $estimate->snapshot(QueueType::DineIn, $c)['people_ahead']);
        $staff = $this->staff();
        $queue = app(QueueService::class);
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn);
        $queue->transition($b, 'cancel', (string) Str::uuid(), null, 'plans_changed');
        $this->assertSame(0, $estimate->snapshot(QueueType::DineIn, $c)['ahead']);
        $this->assertSame(0, $estimate->snapshot(QueueType::DineIn, $c)['estimate_minutes']);
        $this->assertNull($estimate->snapshot(QueueType::DineIn, $a->fresh())['estimate_minutes']);
    }

    public function test_no_show_skip_is_manual_and_eligible_at_the_deadline(): void
    {
        $this->freezeSecond();
        [$ticket,$token] = $this->issue();
        $staff = $this->staff();
        $queue = app(QueueService::class);
        $ticket = $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn);
        $this->actingAs($staff);
        $url = route('staff.transition', [$ticket, 'skip']);
        $data = ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()];
        $this->travelTo($ticket->arrival_deadline->subSecond());
        $this->postJson($url, $data)->assertUnprocessable();

        $this->travelTo($ticket->arrival_deadline);
        $this->get('/tiket/'.$token.'/status')->assertJsonPath('status', 'called');
        $this->post($url, $data)->assertRedirect();
        $this->assertSame(TicketStatus::Skipped, $ticket->fresh()->status);
        $this->assertDatabaseHas('queue_events', [
            'queue_ticket_id' => $ticket->id, 'operation_id' => $data['operation_id'],
            'action' => 'skip', 'reason' => 'no_show', 'from_status' => 'called', 'to_status' => 'skipped',
        ]);
    }

    public function test_customer_cannot_cancel_arrived_ticket(): void
    {
        [$ticket,$token] = $this->issue();
        $staff = $this->staff();
        $queue = app(QueueService::class);
        $ticket = $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn);
        $queue->transition($ticket, 'arrive', (string) Str::uuid(), $staff->id);
        $this->post('/tiket/'.$token.'/batalkan', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid(), 'reason' => 'plans_changed'])->assertSessionHasErrors('action');
        $this->assertSame(TicketStatus::Arrived, $ticket->fresh()->status);
    }

    public function test_public_payload_does_not_leak_customer_details(): void
    {
        [$ticket,$token] = $this->issue('<script>alert(1)</script>');
        $ticket->update(['phone' => '08123456789']);
        $response = $this->get('/tiket/'.$token.'/status')->assertOk();
        $body = $response->getContent();
        $this->assertStringNotContainsString('customer_name', $body);
        $this->assertStringNotContainsString('08123456789', $body);
        $this->assertStringNotContainsString('access_token_hash', $body);
        $this->get('/tiket/'.$token)->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->get('/tiket/'.str_repeat('a', 64))->assertNotFound();
        $this->get('/staf/status')->assertRedirect('/staf/masuk');
    }

    public function test_validation_and_staff_login_work(): void
    {
        $this->post('/antrean', ['queue_type' => 'dine_in', 'customer_name' => '', 'party_size' => 0, 'operation_id' => (string) Str::uuid(), 'access_token' => str_repeat('a', 64)])->assertSessionHasErrors(['customer_name', 'party_size']);
        $this->assertArrayNotHasKey('access_token', session()->getOldInput());
        $staff = $this->staff();
        $this->post('/staf/masuk', ['email' => $staff->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/staf/masuk', ['email' => $staff->email, 'password' => 'password'])->assertRedirect('/staf');
        $this->assertAuthenticatedAs($staff);
        $this->post('/staf/keluar')->assertRedirect('/staf/masuk');
        $this->assertGuest();
    }

    public function test_numbering_does_not_reset_at_midnight_and_default_eta_is_unknown(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(15)->addMinutes(59));
        [$a] = $this->issue();
        $this->travel(2)->minutes();
        [$b] = $this->issue();
        $this->assertSame($a->number + 1, $b->number);
        $this->assertSame(TicketStatus::Waiting, $a->fresh()->status);
        $this->assertNull(app(WaitEstimateService::class)->snapshot(QueueType::DineIn, $b)['estimate_minutes']);
    }

    public function test_illegal_staff_transition_and_foreign_operation_are_rejected(): void
    {
        [$a] = $this->issue();
        $staff = $this->staff();
        $other = $this->staff();
        $queue = app(QueueService::class);
        $op = (string) Str::uuid();
        $this->actingAs($staff)->post('/staf/tiket/'.$a->id.'/complete', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()])->assertSessionHasErrors('action');
        $queue->callNext($op, $staff->id, QueueType::DineIn);
        $this->expectException(ValidationException::class);
        $queue->callNext($op, $other->id, QueueType::DineIn);
    }

    public function test_status_polling_does_not_exhaust_staff_login_limit(): void
    {
        [$ticket,$token] = $this->issue();
        for ($i = 0; $i < 6; $i++) {
            $this->get('/tiket/'.$token.'/status')->assertOk();
        }
        $staff = $this->staff();
        $this->post('/staf/masuk', ['email' => $staff->email, 'password' => 'password'])->assertRedirect('/staf');
    }

    public function test_polled_staff_pagination_stays_on_dashboard_and_preserves_filters(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->issue();
        }

        $response = $this->actingAs($this->staff())->get('/staf/status?queue_type=dine_in&q=Pelanggan&status=waiting')->assertOk();
        $html = $response->json('html');

        $this->assertStringContainsString(e(route('staff.index', ['queue_type' => 'dine_in', 'q' => 'Pelanggan', 'status' => 'waiting', 'page' => 2])), $html);
        $this->assertStringNotContainsString('/staf/status?', $html);
    }

    public function test_staff_manual_add_flashes_one_time_private_ticket_link(): void
    {
        $staff = $this->staff();
        $token = bin2hex(random_bytes(32));
        $expectedUrl = route('ticket.show', ['token' => $token]);

        $response = $this->actingAs($staff)
            ->post('/staf/tambah', [
                'queue_type' => QueueType::DineIn->value,
                'customer_name' => 'Rombongan Besar',
                'party_size' => 14,
                'phone' => null,
                'access_token' => $token,
                'operation_id' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('staff.index', ['queue_type' => QueueType::DineIn->value]));

        $dashboard = $this->actingAs($staff)->get($response->headers->get('Location'));
        $dashboard->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Tautan tiket pribadi · M-001 (Makan di Tempat)')
            ->assertSee('data-copy-link="'.$expectedUrl.'"', false)
            ->assertSee('value="'.$expectedUrl.'"', false);
        $cacheControl = (string) $dashboard->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);

        // One-time flash disappears on the next dashboard load and never leaks into polling.
        $this->actingAs($staff)->get('/staf')
            ->assertOk()
            ->assertDontSee($expectedUrl)
            ->assertDontSee('Tautan tiket pribadi');

        $poll = $this->actingAs($staff)->get('/staf/status?queue_type=dine_in')->assertOk();
        $this->assertStringNotContainsString($token, (string) $poll->getContent());
        $this->assertStringNotContainsString($expectedUrl, (string) $poll->getContent());

        // The provided private link opens the created ticket.
        $this->get('/tiket/'.$token)
            ->assertOk()
            ->assertSee('Rombongan Besar')
            ->assertSee('M-001');
    }

    public function test_polling_endpoints_do_not_overwrite_previous_url_for_validation_redirects(): void
    {
        // Customer join page + /antrean/status poll -> validation error returns to /
        $this->get('/')->assertOk();
        $this->get('/antrean/status')->assertOk();
        $this->post('/antrean', [
            'queue_type' => QueueType::DineIn->value,
            'customer_name' => 'Grup Besar',
            'party_size' => 12,
            'access_token' => bin2hex(random_bytes(32)),
            'operation_id' => (string) Str::uuid(),
        ])->assertRedirect(route('home'))->assertSessionHasErrors('party_size');

        // Customer ticket page + /tiket/{token}/status poll -> validation error returns to /tiket/{token}
        [$ticket, $token] = $this->issue('Surya');
        $this->get('/tiket/'.$token)->assertOk();
        $this->get('/tiket/'.$token.'/status')->assertOk();
        $this->post('/tiket/'.$token.'/beri-giliran', [
            'operation_id' => (string) Str::uuid(),
        ])->assertRedirect(route('ticket.show', ['token' => $token]))->assertSessionHasErrors('action');

        // Staff dashboard + /staf/status poll -> validation error returns to /staf
        $staff = $this->staff();
        $this->actingAs($staff)->get('/staf')->assertOk();
        $this->actingAs($staff)->get('/staf/status?queue_type=dine_in')->assertOk();
        $this->actingAs($staff)->post('/staf/pengaturan/kuota', [
            'queue_type' => QueueType::DineIn->value,
            'active_ticket_quota' => 0,
        ])->assertRedirect(route('staff.index'))->assertSessionHasErrors('active_ticket_quota');
    }
}
