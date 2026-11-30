<?php

namespace Tests\Feature;

use App\Enums\QueueType;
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

class F2RegistrationNumberingTest extends TestCase
{
    use RefreshDatabase;

    private function payload(QueueType $type, int $partySize, string $name = 'Pelanggan F2'): array
    {
        return [
            'queue_type' => $type->value,
            'customer_name' => $name,
            'party_size' => $partySize,
            'phone' => null,
            'operation_id' => (string) Str::uuid(),
            'access_token' => bin2hex(random_bytes(32)),
        ];
    }

    public function test_customer_registration_enforces_1_to_10_party_size_for_both_services_in_id_and_en(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('max="10"', false)
            ->assertSee('hubungi staf');

        $this->withSession(['customer_locale' => 'en'])
            ->get('/')
            ->assertOk()
            ->assertSee('max="10"', false)
            ->assertSee('contact staff');

        foreach (QueueType::cases() as $type) {
            foreach ([1, 10] as $validSize) {
                $data = $this->payload($type, $validSize);
                $this->post('/antrean', $data)->assertRedirect('/tiket/'.$data['access_token']);
            }

            $rejectedId = $this->payload($type, 11);
            $this->withSession(['customer_locale' => 'id'])
                ->from('/')
                ->post('/antrean', $rejectedId)
                ->assertSessionHasErrors([
                    'party_size' => 'Untuk rombongan lebih dari 10 orang, silakan hubungi staf secara langsung.',
                ]);

            $rejectedEn = $this->payload($type, 11);
            $this->withSession(['customer_locale' => 'en'])
                ->from('/')
                ->post('/antrean', $rejectedEn)
                ->assertSessionHasErrors([
                    'party_size' => 'For groups of more than 10 guests, please contact staff directly.',
                ]);
        }

        $this->assertSame(4, QueueTicket::count());
        $settings = QueueSetting::findOrFail(1);
        $this->assertSame(3, $settings->next_dine_in_number);
        $this->assertSame(3, $settings->next_takeaway_number);
    }

    public function test_staff_manual_registration_allows_parties_above_10_up_to_storage_limit(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);

        $this->get('/staf/tambah')
            ->assertOk()
            ->assertSee('max="65535"', false)
            ->assertSee('lebih dari 10 orang dapat didaftarkan oleh staf');

        $dineInLarge = $this->payload(QueueType::DineIn, 12, 'Rombongan Besar DI');
        $this->post('/staf/tambah', $dineInLarge)
            ->assertRedirect(route('staff.index', ['queue_type' => 'dine_in']));

        $takeawayLarge = $this->payload(QueueType::Takeaway, 25, 'Rombongan Besar TA');
        $this->post('/staf/tambah', $takeawayLarge)
            ->assertRedirect(route('staff.index', ['queue_type' => 'takeaway']));

        $this->assertDatabaseHas('queue_tickets', ['queue_type' => 'dine_in', 'number' => 1, 'party_size' => 12]);
        $this->assertDatabaseHas('queue_tickets', ['queue_type' => 'takeaway', 'number' => 1, 'party_size' => 25]);

        $tooLarge = $this->payload(QueueType::DineIn, 65536, 'Terlalu Besar');
        $this->post('/staf/tambah', $tooLarge)->assertSessionHasErrors('party_size');
    }

    public function test_independent_m_and_b_numbering_and_prefix_aware_staff_search(): void
    {
        $queue = app(QueueService::class);
        $m1 = $queue->issue(['queue_type' => 'dine_in', 'customer_name' => 'Tamu Meja Satu', 'party_size' => 4], bin2hex(random_bytes(32)), (string) Str::uuid());
        $b1 = $queue->issue(['queue_type' => 'takeaway', 'customer_name' => 'Tamu Bungkus Satu', 'party_size' => 2], bin2hex(random_bytes(32)), (string) Str::uuid());
        $m2 = $queue->issue(['queue_type' => 'dine_in', 'customer_name' => 'Tamu Meja Dua', 'party_size' => 3], bin2hex(random_bytes(32)), (string) Str::uuid());
        $b2 = $queue->issue(['queue_type' => 'takeaway', 'customer_name' => 'Tamu Bungkus Dua', 'party_size' => 1], bin2hex(random_bytes(32)), (string) Str::uuid());

        $this->assertSame('M-001', $m1->displayNumber());
        $this->assertSame('B-001', $b1->displayNumber());
        $this->assertSame('M-002', $m2->displayNumber());
        $this->assertSame('B-002', $b2->displayNumber());

        $this->actingAs(User::factory()->create());

        // Matching prefix finds the exact ticket in its own tab.
        $this->get('/staf?queue_type=dine_in&q=M-001')->assertOk()
            ->assertSee('Tamu Meja Satu')->assertDontSee('Tamu Meja Dua');
        $this->get('/staf?queue_type=dine_in&q=m-2')->assertOk()
            ->assertSee('Tamu Meja Dua')->assertDontSee('Tamu Meja Satu');
        $this->get('/staf?queue_type=takeaway&q=B-001')->assertOk()
            ->assertSee('Tamu Bungkus Satu')->assertDontSee('Tamu Bungkus Dua');
        $this->get('/staf?queue_type=takeaway&q=002')->assertOk()
            ->assertSee('Tamu Bungkus Dua')->assertDontSee('Tamu Bungkus Satu');

        // Opposite or retired prefix must not falsely match the same numeric value in the active tab.
        $this->get('/staf?queue_type=takeaway&q=M-001')->assertOk()
            ->assertDontSee('Tamu Bungkus Satu')->assertSee('Tidak ada antrean yang cocok');
        $this->get('/staf?queue_type=dine_in&q=B-001')->assertOk()
            ->assertDontSee('Tamu Meja Satu')->assertSee('Tidak ada antrean yang cocok');
        $this->get('/staf?queue_type=dine_in&q=A-001')->assertOk()
            ->assertDontSee('Tamu Meja Satu')->assertSee('Tidak ada antrean yang cocok');
    }

    public function test_numbering_migration_initializes_counters_and_guards_rollback(): void
    {
        $originalConnection = DB::getDefaultConnection();
        $connection = 'service_numbering_migration_testing';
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

            $migration = require database_path('migrations/2026_11_30_000001_add_service_ticket_numbering.php');
            $migration->up();

            $this->assertSame(1, (int) DB::table('queue_settings')->where('id', 1)->value('next_dine_in_number'));
            $this->assertSame(1, (int) DB::table('queue_settings')->where('id', 1)->value('next_takeaway_number'));

            // Both queues can now hold number 1 simultaneously.
            $dineIn = app(QueueService::class)->issue(['queue_type' => 'dine_in', 'customer_name' => 'A', 'party_size' => 2], bin2hex(random_bytes(32)), (string) Str::uuid());
            $takeaway = app(QueueService::class)->issue(['queue_type' => 'takeaway', 'customer_name' => 'B', 'party_size' => 2], bin2hex(random_bytes(32)), (string) Str::uuid());
            $this->assertSame('M-001', $dineIn->displayNumber());
            $this->assertSame('B-001', $takeaway->displayNumber());

            // Rollback must refuse when duplicate numbers exist across queues.
            try {
                $migration->down();
                $this->fail('Rollback allowed duplicate numbers under global unique index.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('share identical numbers', $exception->getMessage());
            }

            // When numbers do not collide across queues, rollback succeeds cleanly.
            DB::table('queue_tickets')->where('id', $takeaway->id)->update(['number' => 2]);
            $migration->down();
            $this->assertFalse(Schema::hasColumn('queue_settings', 'next_dine_in_number'));
            $this->assertFalse(Schema::hasColumn('queue_settings', 'next_takeaway_number'));
        } finally {
            DB::purge($connection);
            DB::setDefaultConnection($originalConnection);
            app()->forgetInstance('db.schema');
            Schema::clearResolvedInstance('db.schema');
        }
    }
}
