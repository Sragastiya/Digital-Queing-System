<?php

namespace Tests\Feature;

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
}
