<?php

namespace Tests\Feature;

use App\Enums\QueueOperationMode;
use App\Enums\QueueOperationReason;
use App\Enums\QueueType;
use App\Models\User;
use App\Services\QueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BilingualUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_pages_default_to_indonesian_and_switch_to_english(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('<html lang="id">', false)
            ->assertSee('Ambil nomor antrean')
            ->assertSee('Makan di Tempat')
            ->assertSee('Bawa Pulang');

        $this->from('/')->post('/bahasa', ['locale' => 'en'])
            ->assertRedirect('/');

        $this->get('/')
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('Get a queue number')
            ->assertSee('Dine-in')
            ->assertSee('Takeaway')
            ->assertDontSee('Ambil nomor antrean');
    }

    public function test_query_lang_switches_locale_and_persists_across_ticket_and_options_pages(): void
    {
        $token = bin2hex(random_bytes(32));
        app(QueueService::class)->issue([
            'queue_type' => QueueType::DineIn->value,
            'customer_name' => 'Alex',
            'party_size' => 2,
        ], $token, (string) Str::uuid());

        $this->get('/tiket/'.$token.'?lang=en')
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('Dine-in')
            ->assertSee('Waiting')
            ->assertSee('Change or cancel queue');

        $this->get('/tiket/'.$token.'/pilihan')
            ->assertOk()
            ->assertSee('Queue options')
            ->assertSee('Switch service')
            ->assertSee('Give turn')
            ->assertSee('Cancel queue');

        $this->get('/tiket/'.$token.'/status')
            ->assertOk()
            ->assertJsonPath('queue_label', 'Dine-in')
            ->assertJsonPath('label', 'Waiting');
    }

    public function test_validation_errors_and_staff_dashboard_locale_isolation(): void
    {
        $this->withSession(['customer_locale' => 'en'])
            ->from('/')
            ->post('/antrean', [
                'operation_id' => (string) Str::uuid(),
                'access_token' => bin2hex(random_bytes(32)),
            ])
            ->assertSessionHasErrors([
                'queue_type' => 'Please select a service type first.',
                'customer_name' => 'Customer name is required.',
                'party_size' => 'Party size is required.',
            ]);

        $staff = User::factory()->create();
        $this->actingAs($staff)
            ->withSession(['customer_locale' => 'en'])
            ->get('/staf')
            ->assertOk()
            ->assertSee('<html lang="id">', false)
            ->assertSee('Kelola antrean');
    }

    public function test_queue_service_errors_are_localized_for_english_customers(): void
    {
        $queue = app(QueueService::class);
        $token = bin2hex(random_bytes(32));
        $ticket = $queue->issue([
            'queue_type' => QueueType::DineIn->value,
            'customer_name' => 'Alex',
            'party_size' => 2,
        ], $token, (string) Str::uuid());

        $this->withSession(['customer_locale' => 'en'])
            ->from('/tiket/'.$token)
            ->post('/tiket/'.$token.'/beri-giliran', ['operation_id' => (string) Str::uuid()])
            ->assertSessionHasErrors([
                'action' => 'There are no customers waiting behind you. Your position was not changed.',
            ]);

        $this->withSession(['customer_locale' => 'en'])
            ->from('/tiket/'.$token)
            ->post('/tiket/'.$token.'/ubah-layanan', [
                'operation_id' => (string) Str::uuid(),
                'queue_type' => QueueType::DineIn->value,
            ])
            ->assertSessionHasErrors([
                'queue_type' => 'Please choose a different service from your current ticket.',
            ]);

        $staff = User::factory()->create();
        $queue->changeOperationMode(QueueOperationMode::Paused, 0, $staff->id, QueueOperationReason::KitchenPrep->value);

        $this->withSession(['customer_locale' => 'en'])
            ->from('/tiket/'.$token)
            ->post('/tiket/'.$token.'/beri-giliran', ['operation_id' => (string) Str::uuid()])
            ->assertSessionHasErrors([
                'action' => 'Queue is Paused. Service must resume before performing this action.',
            ]);

        $queue->changeOperationMode(QueueOperationMode::Open, 1, $staff->id);
        $queue->callNext((string) Str::uuid(), $staff->id, QueueType::DineIn, $ticket->id);

        $this->withSession(['customer_locale' => 'en'])
            ->from('/tiket/'.$token)
            ->post('/tiket/'.$token.'/beri-giliran', ['operation_id' => (string) Str::uuid()])
            ->assertSessionHasErrors([
                'action' => 'Switching service and giving turn are only available while waiting. Please check the latest status.',
            ]);
    }

    public function test_customer_ticket_page_shows_localized_copy_link_button_only_while_active(): void
    {
        $queue = app(QueueService::class);
        $token = bin2hex(random_bytes(32));
        $ticket = $queue->issue([
            'queue_type' => QueueType::DineIn->value,
            'customer_name' => 'Alex',
            'party_size' => 2,
        ], $token, (string) Str::uuid());

        $this->get('/tiket/'.$token)
            ->assertOk()
            ->assertSee('data-copy-link="current"', false)
            ->assertSee('Salin tautan tiket');

        $this->withSession(['customer_locale' => 'en'])
            ->get('/tiket/'.$token)
            ->assertOk()
            ->assertSee('data-copy-link="current"', false)
            ->assertSee('Copy ticket link');

        $queue->transition($ticket, 'cancel', (string) Str::uuid(), null, 'plans_changed');

        $this->withSession(['customer_locale' => 'en'])
            ->get('/tiket/'.$token)
            ->assertOk()
            ->assertDontSee('data-copy-link="current"', false)
            ->assertDontSee('Copy ticket link');
    }
}
