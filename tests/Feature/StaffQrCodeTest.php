<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\QrCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class StaffQrCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_access_staff_qr_page_or_svg_download(): void
    {
        $this->get('/staf/qr')->assertRedirect(route('login'));
        $this->get('/staf/qr/svg')->assertRedirect(route('login'));
    }

    public function test_authenticated_staff_can_view_printable_qr_page_with_default_origin(): void
    {
        $staff = User::factory()->create();

        $expectedDefault = app(QrCodeService::class)->normalizeRegistrationUrl((string) config('app.url'));

        $response = $this->actingAs($staff)->get('/staf/qr');

        $response->assertOk()
            ->assertViewIs('staff.qr')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Kode QR pendaftaran')
            ->assertSee('Scan QR untuk Ambil Nomor Antrean')
            ->assertSee('Makan di Tempat (M)')
            ->assertSee('Bawa Pulang (B)')
            ->assertSee('data-print-page', false)
            ->assertSee('data-copy-link="'.$expectedDefault.'"', false)
            ->assertSee('<svg xmlns="http://www.w3.org/2000/svg"', false)
            ->assertSee('href="'.route('staff.qr.download').'"', false)
            ->assertSee('class="sidebar-link nav-active"', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee('href="'.route('staff.qr').'"', false)
            ->assertSee('Ponsel pelanggan tidak dapat membuka');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    public function test_staff_dashboard_sidebar_includes_qr_navigation_link(): void
    {
        $staff = User::factory()->create();

        $this->actingAs($staff)->get('/staf')
            ->assertOk()
            ->assertSee('href="'.route('staff.qr').'"', false)
            ->assertSee('Kode QR');
    }

    public function test_staff_can_generate_qr_for_valid_lan_or_domain_origin(): void
    {
        $staff = User::factory()->create();
        $qr = app(QrCodeService::class);

        $lanResponse = $this->actingAs($staff)->get('/staf/qr?url='.urlencode('http://192.168.18.10:8085'));
        $lanResponse->assertOk()
            ->assertSee('http://192.168.18.10:8085')
            ->assertSee('Gunakan alamat saat ini')
            ->assertSee($qr->toSvg('http://192.168.18.10:8085/', ariaLabel: 'Kode QR pendaftaran antrean http://192.168.18.10:8085/'), false)
            ->assertDontSee('Ponsel pelanggan tidak dapat membuka')
            ->assertDontSee('Alamat pendaftaran belum valid.');

        $httpsResponse = $this->actingAs($staff)->get('/staf/qr?url='.urlencode('HTTPS://Antrean.Example.Test:443/'));
        $httpsResponse->assertOk()
            ->assertSee('https://antrean.example.test')
            ->assertSee('data-copy-link="https://antrean.example.test/"', false)
            ->assertDontSee('Alamat pendaftaran belum valid.');
    }

    public function test_staff_qr_rejects_private_ticket_paths_and_unsafe_urls(): void
    {
        $staff = User::factory()->create();
        $invalidUrls = [
            'http://192.168.18.10:8085/tiket/secrettoken123',
            'http://192.168.18.10:8085/staf',
            'https://antrean.example.test/daftar',
            'https://antrean.example.test/?token=abc',
            'https://antrean.example.test/#hash',
            'javascript:alert(1)',
            'ftp://antrean.example.test/',
            'https://user:pass@antrean.example.test/',
            'not-a-url',
            'https://'.str_repeat('a', 175).'.test/',
        ];

        $expectedDefault = app(QrCodeService::class)->normalizeRegistrationUrl((string) config('app.url'));

        foreach ($invalidUrls as $badUrl) {
            $page = $this->actingAs($staff)->get('/staf/qr?url='.urlencode($badUrl));
            $page->assertOk()
                ->assertSee('Alamat pendaftaran belum valid.')
                ->assertSee('data-copy-link="'.$expectedDefault.'"', false);

            $download = $this->actingAs($staff)->get('/staf/qr/svg?url='.urlencode($badUrl));
            $download->assertStatus(422);
        }

        // Non-string array parameter must also be rejected cleanly.
        $this->actingAs($staff)->get('/staf/qr?url[]=http://192.168.18.10:8085/')
            ->assertOk()
            ->assertSee('Alamat pendaftaran belum valid.');

        $this->actingAs($staff)->get('/staf/qr/svg?url[]=http://192.168.18.10:8085/')
            ->assertStatus(422);
    }

    public function test_staff_can_download_valid_qr_svg_attachment(): void
    {
        $staff = User::factory()->create();
        $qr = app(QrCodeService::class);
        $target = 'http://192.168.18.25:8085/';

        $response = $this->actingAs($staff)->get('/staf/qr/svg?url='.urlencode($target));

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="qr-antrean-bu-andika.svg"')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);

        $svg = $response->getContent();
        $this->assertSame($qr->toSvg($target, ariaLabel: 'Kode QR pendaftaran antrean '.$target), $svg);
        $this->assertNotFalse(@simplexml_load_string($svg));
    }

    public function test_qr_service_produces_valid_matrices_and_normalizes_origins(): void
    {
        $qr = app(QrCodeService::class);

        $this->assertSame('http://example.test/', $qr->normalizeRegistrationUrl('http://EXAMPLE.test:80'));
        $this->assertSame('https://example.test/', $qr->normalizeRegistrationUrl('https://example.test:443/'));
        $this->assertSame('http://192.168.1.5:8085/', $qr->normalizeRegistrationUrl('  http://192.168.1.5:8085  '));
        $this->assertTrue($qr->isLocalhostUrl('http://127.0.0.1:8085/'));
        $this->assertTrue($qr->isLocalhostUrl('http://127.0.0.2:8085/'));
        $this->assertTrue($qr->isLocalhostUrl('http://[::1]:8085/'));
        $this->assertTrue($qr->isLocalhostUrl('http://[0:0:0:0:0:0:0:1]:8085/'));
        $this->assertTrue($qr->isLocalhostUrl('http://localhost:8000/'));
        $this->assertFalse($qr->isLocalhostUrl('http://192.168.1.5:8085/'));
        $this->assertSame('http://[2001:db8::1]:8085/', $qr->normalizeRegistrationUrl('http://[2001:DB8::1]:8085'));

        // Verify matrix dimensions & finder patterns for V1, V9, and V10 (16-bit length).
        $shortMatrix = $qr->encodeMatrix('http://a.io/');
        $this->assertCount(21, $shortMatrix);
        $this->assertTrue($shortMatrix[0][0]);
        $this->assertTrue($shortMatrix[3][3]);
        $this->assertFalse($shortMatrix[1][1]);
        $this->assertTrue($shortMatrix[0][20]);
        $this->assertTrue($shortMatrix[20][0]);

        $longMatrix = $qr->encodeMatrix('https://'.str_repeat('a', 55).'.'.str_repeat('b', 55).'.'.str_repeat('c', 45).'.id/');
        $this->assertCount(53, $longMatrix); // Version 9 = 4*9 + 17 = 53

        $v10Matrix = $qr->encodeMatrix(str_repeat('x', 200));
        $this->assertCount(57, $v10Matrix); // Version 10 = 4*10 + 17 = 57

        $this->expectException(InvalidArgumentException::class);
        $qr->encodeMatrix(str_repeat('x', 214));
    }

    public function test_staff_qr_falls_back_cleanly_when_request_host_is_unsupported(): void
    {
        $staff = User::factory()->create();

        $this->actingAs($staff)
            ->withHeaders(['Host' => 'bad_underscore_host:8085'])
            ->get('/staf/qr')
            ->assertOk()
            ->assertSee('<svg xmlns="http://www.w3.org/2000/svg"', false);

        $this->actingAs($staff)
            ->withHeaders(['Host' => 'bad_underscore_host:8085'])
            ->get('/staf/qr/svg?url='.urlencode('http://192.168.18.10:8085/'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml; charset=UTF-8');

        $this->actingAs($staff)
            ->get('/staf/qr/svg?url='.urlencode('http://12345/'))
            ->assertStatus(422)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
