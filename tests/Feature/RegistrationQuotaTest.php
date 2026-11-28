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

class RegistrationQuotaTest extends TestCase
{
    use RefreshDatabase;

    private function registration(QueueType $type, int $partySize = 2): array
    {
        return [
            'queue_type' => $type->value, 'customer_name' => 'Pelanggan uji', 'party_size' => $partySize,
            'operation_id' => (string) Str::uuid(), 'access_token' => bin2hex(random_bytes(32)),
        ];
    }

    private function issue(QueueType $type, int $partySize = 2): QueueTicket
    {
        $data = $this->registration($type, $partySize);

        return app(QueueService::class)->issue($data, $data['access_token'], $data['operation_id']);
    }

    private function callData(QueueTicket $ticket): array
    {
        return [
            'queue_type' => $ticket->queue_type->value,
            'operation_id' => (string) Str::uuid(),
            'expected_ticket_id' => $ticket->id,
        ];
    }

    public function test_only_staff_can_configure_and_clear_each_services_quota(): void
    {
        $url = '/staf/pengaturan/kuota';
        $data = ['queue_type' => 'takeaway', 'active_ticket_quota' => 2];
        $this->get('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.quota', null)
            ->assertJsonPath('services.takeaway.quota', null)
            ->assertJsonPath('services.takeaway.full', false);
        $this->post($url, $data)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create());

        foreach ([0, -1, 1.5, 2147483648] as $invalid) {
            $this->postJson($url, ['queue_type' => 'takeaway', 'active_ticket_quota' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('active_ticket_quota');
        }
        $this->postJson($url, ['queue_type' => 'other', 'active_ticket_quota' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('queue_type');

        $this->post($url, $data)->assertRedirect();
        $this->post($url, ['queue_type' => 'dine_in', 'active_ticket_quota' => 5])->assertRedirect();
        $this->post($url, ['queue_type' => 'takeaway', 'active_ticket_quota' => ''])->assertRedirect();
        $this->get('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.quota', 5)
            ->assertJsonPath('services.takeaway.quota', null)
            ->assertJsonPath('services.takeaway.full', false);
    }

    public function test_quota_counts_active_tickets_and_reopens_after_terminal_transitions(): void
    {
        $this->freezeSecond();
        $dine = QueueType::DineIn;
        $first = $this->issue($dine, 5);
        $second = $this->issue($dine, 6);
        $third = $this->issue($dine, 7);
        $this->issue(QueueType::Takeaway);
        QueueSetting::findOrFail(1)->update(['dine_in_active_ticket_quota' => 3, 'takeaway_active_ticket_quota' => 2]);
        $staff = User::factory()->create();
        $queue = app(QueueService::class);

        // Reaching quota does not block calls or check-in.
        $called = $queue->callNext((string) Str::uuid(), $staff->id, $dine);
        $this->assertSame($first->id, $called->id);
        $this->assertSame($second->id, $queue->callNext((string) Str::uuid(), $staff->id, $dine)->id);
        $queue->transition($second, 'arrive', (string) Str::uuid(), $staff->id);

        $this->get('/antrean/status')->assertOk()
            ->assertJsonPath('services.dine_in.active_count', 3)
            ->assertJsonPath('services.dine_in.full', true)
            ->assertJsonPath('services.takeaway.active_count', 1)
            ->assertJsonPath('services.takeaway.full', false)
            ->assertDontSee('Pelanggan uji');
        $this->get('/')->assertOk()->assertSee('Penuh');

        $this->travelTo($called->arrival_deadline);
        $queue->transition($first, 'skip', (string) Str::uuid(), $staff->id);
        $this->get('/antrean/status')->assertJsonPath('services.dine_in.active_count', 2)
            ->assertJsonPath('services.dine_in.full', false);
        $queue->transition($second, 'complete', (string) Str::uuid(), $staff->id);
        $this->get('/antrean/status')->assertJsonPath('services.dine_in.active_count', 1);
        $queue->transition($third, 'cancel', (string) Str::uuid(), null, 'other');
        $this->get('/antrean/status')->assertJsonPath('services.dine_in.active_count', 0)
            ->assertJsonPath('services.takeaway.active_count', 1);
    }

    public function test_full_quota_rejects_customer_and_staff_issues_but_preserves_exact_replay(): void
    {
        QueueSetting::findOrFail(1)->update(['dine_in_active_ticket_quota' => 1]);
        $first = $this->registration(QueueType::DineIn);
        $this->post('/antrean', $first)->assertRedirect('/tiket/'.$first['access_token']);
        $this->post('/antrean', $first)->assertRedirect('/tiket/'.$first['access_token']);
        $this->postJson('/antrean', $this->registration(QueueType::DineIn))
            ->assertUnprocessable()->assertJsonValidationErrors('queue_type');

        $this->actingAs(User::factory()->create());
        $this->postJson('/staf/tambah', $this->registration(QueueType::DineIn))
            ->assertUnprocessable()->assertJsonValidationErrors('queue_type');
        $this->assertSame(1, QueueTicket::count());
        $this->assertSame(1, QueueEvent::count());
        $this->assertSame(2, QueueSetting::findOrFail(1)->next_number);

        $takeaway = $this->registration(QueueType::Takeaway);
        $this->post('/staf/tambah', $takeaway)->assertRedirect(route('staff.index', ['queue_type' => 'takeaway']));
        $this->assertDatabaseHas('queue_tickets', ['queue_type' => 'takeaway', 'number' => 2]);
    }

    public function test_full_transfer_destination_preserves_the_source_until_a_place_opens(): void
    {
        $dine = $this->registration(QueueType::DineIn);
        $this->post('/antrean', $dine)->assertRedirect();
        $source = QueueTicket::firstOrFail();
        $destination = $this->issue(QueueType::Takeaway);
        QueueSetting::findOrFail(1)->update(['takeaway_active_ticket_quota' => 1]);
        $url = '/tiket/'.$dine['access_token'].'/ubah-layanan';
        $data = ['queue_type' => 'takeaway', 'operation_id' => (string) Str::uuid()];

        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('queue_type');
        $this->assertSame(TicketStatus::Waiting, $source->fresh()->status);
        $this->assertSame(2, QueueTicket::count());
        $this->assertSame(3, QueueSetting::findOrFail(1)->next_number);
        $this->assertFalse(QueueEvent::where('operation_id', $data['operation_id'])->exists());

        app(QueueService::class)->transition($destination, 'cancel', (string) Str::uuid(), null, 'other');
        $redirect = $this->post($url, $data)->assertRedirect()->headers->get('Location');
        $this->post($url, $data)->assertRedirect($redirect);
        $this->assertSame(TicketStatus::Cancelled, $source->fresh()->status);
        $this->assertDatabaseHas('queue_tickets', ['queue_type' => 'takeaway', 'number' => 3, 'status' => 'waiting']);
        $this->assertSame(1, QueueEvent::where('operation_id', $data['operation_id'])->count());
        $this->get('/antrean/status')->assertJsonPath('services.dine_in.active_count', 0)
            ->assertJsonPath('services.takeaway.active_count', 1)->assertJsonPath('services.takeaway.full', true);
    }

    public function test_staff_preview_uses_queue_order_and_a_stale_candidate_cannot_call_another_party(): void
    {
        $this->issue(QueueType::Takeaway);
        $first = $this->issue(QueueType::DineIn, 2);
        $second = $this->issue(QueueType::DineIn, 8);
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $stale = $this->callData($first);
        app(QueueService::class)->giveTurn($first, (string) Str::uuid());

        $filters = '?queue_type=dine_in&q=not-in-the-list&status=arrived&page=2';
        $this->get('/staf'.$filters)->assertOk()
            ->assertViewHas('nextWaiting', fn (QueueTicket $ticket) => $ticket->is($second));
        $html = $this->get('/staf/status'.$filters)->assertOk()->json('html');
        $this->assertMatchesRegularExpression('/name="expected_ticket_id"\s+value="'.$second->id.'"/', $html);
        $this->assertStringContainsString($second->displayNumber(), $html);
        $this->assertStringContainsString('8 orang', $html);

        $this->postJson('/staf/panggil', $stale)->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame(TicketStatus::Waiting, $first->fresh()->status);
        $this->assertSame(TicketStatus::Waiting, $second->fresh()->status);
        $this->assertFalse(QueueEvent::where('operation_id', $stale['operation_id'])->exists());

        $current = $this->callData($second);
        $this->post('/staf/panggil', $current)->assertRedirect();
        $this->post('/staf/panggil', $current)->assertRedirect();
        $this->assertSame(TicketStatus::Called, $second->fresh()->status);
        $this->assertSame(TicketStatus::Waiting, $first->fresh()->status);

        $this->post('/staf/panggil', ['queue_type' => 'dine_in', 'operation_id' => (string) Str::uuid()])
            ->assertRedirect();
        $this->assertSame(TicketStatus::Called, $first->fresh()->status);
    }
}
