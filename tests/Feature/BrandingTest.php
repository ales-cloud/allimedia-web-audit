<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class BrandingTest extends TestCase
{
    use RefreshDatabase;

    private const LOGO_HASH = '042b39422ae27ed01535bc2ea4494cc8eec7920b605c28abc87887a6d72b6040';

    private const ICON_HASH = '034426db901d636f2bf92e65d30ca2c5cbf1d5c1b312f9f5a2f29e0d1b667f2a';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_originalni_logo_ma_nezmeneny_obsah_a_rozmery(): void
    {
        $path = public_path(config('audit.branding_logo'));
        $this->assertSame(self::LOGO_HASH, hash_file('sha256', $path));
        $size = getimagesize($path);
        $this->assertIsArray($size);
        $this->assertSame([1400, 400, 'image/webp'], [$size[0], $size[1], $size['mime']]);
    }

    public function test_verejne_prihlasovaci_a_chybove_stranky_obsahuji_logo(): void
    {
        foreach (['/' => 200, '/login' => 200, '/neexistujici-stranka' => 404] as $url => $status) {
            $this->get($url)->assertStatus($status)
                ->assertSee(asset(config('audit.branding_logo')), false)
                ->assertSee('alt="Allimedia.cz"', false)
                ->assertSee('width="1400"', false)
                ->assertSee('height="400"', false)
                ->assertSee(asset(config('audit.branding_icon')), false)
                ->assertSee('rel="apple-touch-icon"', false)
                ->assertSee(asset('favicon.ico'), false)
                ->assertSee(asset('site.webmanifest'), false);
        }
    }

    public function test_administrace_a_nastaveni_mfa_pouzivaji_stejne_logo(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['test-recovery-code'])),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->actingAs($owner)->withSession([...$this->mfaSession($owner),
            'auth.password_confirmed_at' => time(),
        ]);
        foreach (['/admin', '/admin/security'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee(asset(config('audit.branding_logo')), false)
                ->assertSee(asset(config('audit.branding_icon')), false)
                ->assertSee('rel="apple-touch-icon"', false);
        }
    }

    public function test_pdf_sablona_vklada_presne_originalni_bajty_a_escapuje_text(): void
    {
        $evidence = '<script>alert("neduveryhodny obsah")</script>';
        $html = Blade::render(
            '<x-report-document :title="$title"><h1>{{ $title }}</h1><p>{{ $evidence }}</p></x-report-document>',
            ['title' => 'Ověření brandingu', 'evidence' => $evidence],
        );

        $this->assertStringContainsString('data:image/webp;base64,'.base64_encode(file_get_contents(public_path(config('audit.branding_logo')))), $html);
        $this->assertStringContainsString('width="1400"', $html);
        $this->assertStringContainsString('height="400"', $html);
        $this->assertStringContainsString('border-brand', $html);
        $this->assertStringContainsString('border-brand-dark', $html);
        $this->assertStringContainsString(e($evidence), $html);
        $this->assertStringNotContainsString($evidence, $html);
        $this->assertStringNotContainsString('livewire', $html);
        $this->assertStringContainsString(asset(config('audit.branding_icon')), $html);
    }

    public function test_originalni_ikona_a_kompatibilni_velikosti(): void
    {
        $path = public_path(config('audit.branding_icon'));
        $this->assertSame(self::ICON_HASH, hash_file('sha256', $path));
        $size = getimagesize($path);
        $this->assertIsArray($size);
        $this->assertSame([1250, 1250, 'image/webp'], [$size[0], $size[1], $size['mime']]);

        foreach ([16, 32, 48, 192, 512] as $dimension) {
            $size = getimagesize(public_path("images/branding/favicon-{$dimension}x{$dimension}.png"));
            $this->assertIsArray($size);
            $this->assertSame([$dimension, $dimension, 'image/png'], [$size[0], $size[1], $size['mime']]);
        }
        $size = getimagesize(public_path('apple-touch-icon.png'));
        $this->assertIsArray($size);
        $this->assertSame([180, 180, 'image/png'], [$size[0], $size[1], $size['mime']]);
        $ico = file_get_contents(public_path('favicon.ico'));
        $this->assertIsString($ico);
        $this->assertSame("\x00\x00\x01\x00\x03\x00", substr($ico, 0, 6));
    }
}
