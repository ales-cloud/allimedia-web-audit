<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Integrations\Leads\IntegrationIdentity;
use App\Modules\Integrations\Leads\LeadJournal;
use App\Modules\Leads\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LeadsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private IntegrationIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leads_integration.enabled' => true, 'leads_integration.legal_approved' => true, 'cache.prefix' => 'leads-test:'.Str::uuid().':']);
        $owner = User::factory()->create(['role' => 'owner']);
        $this->identity = IntegrationIdentity::create(['user_id' => $owner->id, 'name' => 'Lokální fixture', 'secret' => bin2hex(random_bytes(32)), 'expires_at' => now()->addDay()]);
    }

    private function lead(array $overrides = []): Lead
    {
        return Lead::create(array_merge(['email' => 'fixture@example.test', 'email_hash' => hash('sha256', (string) Str::uuid()),
            'domain' => 'example.test', 'categories' => ['seo'], 'verified_at' => now(), 'marketing_consent' => true,
            'consent_version' => 'test.1', 'consented_at' => now(), 'retention_until' => now()->addDays(30)], $overrides));
    }

    public function test_integracni_administrace_vyzaduje_vlastnika_a_mfa(): void
    {
        $this->get('/admin/leads-integration')->assertRedirect('/login');
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($owner)->get('/admin/leads-integration')->assertRedirect('/admin/security');
        $this->actingAs($owner)->withSession($this->mfaSession($owner))->get('/admin/leads-integration')
            ->assertOk()->assertSee('Allimedia Leads')->assertDontSee($this->identity->secret);
        $this->post('/admin/leads-integration/'.$this->identity->id.'/revoke')->assertNotFound();
    }

    public function test_jednorazovy_soubor_a_revokace_vlastni_identity(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($owner)->withSession($this->mfaSession($owner));
        $response = $this->post('/admin/leads-integration', ['name' => 'Testovací propojení'])->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Cache-Control', 'no-store, private');
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $data['secret']);
        $this->get('/admin/leads-integration')->assertOk()->assertDontSee($data['secret']);
        $this->post('/admin/leads-integration/'.$data['identity'].'/revoke')->assertRedirect('/admin/leads-integration');
        $this->assertNotNull(IntegrationIdentity::findOrFail($data['identity'])->revoked_at);
    }

    private function headers(string $path, string $method = 'GET', string $body = '[]', ?string $nonce = null, ?int $time = null): array
    {
        $time ??= time();
        $nonce ??= bin2hex(random_bytes(16));
        $canonical = implode("\n", [$method, $path, (string) $time, $nonce, hash('sha256', $body)]);
        return ['X-Allimedia-Identity' => $this->identity->id, 'X-Allimedia-Time' => (string) $time,
            'X-Allimedia-Nonce' => $nonce, 'X-Allimedia-Signature' => hash_hmac('sha256', $canonical, $this->identity->secret), 'Accept' => 'application/json'];
    }

    private function feed(string $query = ''): \Illuminate\Testing\TestResponse
    {
        $path = '/api/integrations/leads/v1/changes'.$query;
        return $this->getJson('https://localhost'.$path, $this->headers($path));
    }

    public function test_vypnuti_a_https_jsou_vynucene(): void
    {
        config(['leads_integration.enabled' => false]);
        $this->feed()->assertServiceUnavailable();
        config(['leads_integration.enabled' => true, 'leads_integration.legal_approved' => false]);
        $this->feed()->assertServiceUnavailable();
        config(['leads_integration.legal_approved' => true]);
        $path = '/api/integrations/leads/v1/changes';
        $this->getJson('http://localhost'.$path, $this->headers($path))->assertForbidden();
    }

    public function test_auth_revokace_expirace_podpis_a_replay(): void
    {
        $path = '/api/integrations/leads/v1/changes';
        $this->getJson('https://localhost'.$path)->assertUnauthorized();
        $headers = $this->headers($path);
        $this->getJson('https://localhost'.$path, $headers)->assertOk();
        $this->getJson('https://localhost'.$path, $headers)->assertStatus(409);
        $this->getJson('https://localhost'.$path, $this->headers($path, time: time() - 1000))->assertUnauthorized();
        $bad = $this->headers($path);
        $bad['X-Allimedia-Signature'] = str_repeat('0', 64);
        $this->getJson('https://localhost'.$path, $bad)->assertUnauthorized();
        $this->identity->update(['revoked_at' => now()]);
        $this->feed()->assertUnauthorized();
        $this->identity->update(['revoked_at' => null, 'expires_at' => now()->subMinute()]);
        $this->feed()->assertUnauthorized();
    }

    public function test_povolene_jsou_jen_overene_souhlasne_kontakty_a_whitelist(): void
    {
        $lead = $this->lead();
        $this->lead(['marketing_consent' => false]);
        $this->lead(['verified_at' => null]);
        $this->lead(['retention_until' => now()->subMinute()]);
        $response = $this->feed()->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $events = $response->json('events');
        $this->assertCount(1, $events);
        $this->assertSame($lead->id, $events[0]['id']);
        $this->assertSame(['id', 'email', 'domain', 'created_at', 'verified_at', 'retention_until', 'consent', 'audit'], array_keys($events[0]['data']));
        foreach (['email_hash', 'secret', 'evidence', 'report_token', 'private_key', 'normalized_url'] as $key) {
            $this->assertStringNotContainsString('"'.$key.'"', $response->getContent());
        }
        $this->assertStringNotContainsString($lead->email, DB::table('lead_sync_events')->first()->payload);
        $this->assertStringNotContainsString($this->identity->secret, DB::table('lead_integrations')->first()->secret);
    }

    public function test_strankovani_deduplikace_zmeny_a_odvolani_souhlasu(): void
    {
        config(['leads_integration.page_size' => 1]);
        $a = $this->lead();
        $b = $this->lead();
        $page = $this->feed()->assertOk()->json();
        $this->assertTrue($page['has_more']);
        $second = $this->feed('?after='.$page['cursor'].'&generation='.$page['generation'])->assertOk()->json();
        $this->assertFalse($second['has_more']);
        $this->feed('?after='.$second['cursor'].'&generation='.$page['generation'])->assertOk()->assertJsonCount(0, 'events');
        $this->assertSame(2, DB::table('lead_sync_events')->count());
        $a->update(['marketing_consent' => false]);
        $deleted = $this->feed('?after='.$second['cursor'])->assertOk()->json('events.0');
        $this->assertSame('lead.deleted', $deleted['type']);
        $this->assertNull($deleted['data']);
        $this->assertSame('{}', DB::table('lead_sync_events')->where('id', $a->id)->value('payload'));
        $this->assertNotNull($b->fresh());
    }

    public function test_vymaz_je_idempotentni_a_smaze_souhlasy_a_ostatni_kontakty_adresy(): void
    {
        $lead = $this->lead();
        $other = $this->lead(['email_hash' => $lead->email_hash]);
        $this->feed()->assertOk();
        $path = '/api/integrations/leads/v1/erase';
        $body = json_encode(['id' => $lead->id], JSON_THROW_ON_ERROR);
        for ($i = 0; $i < 2; $i++) {
            $this->call('POST', 'https://localhost'.$path, [], [], [], $this->transformHeadersToServerVars(array_merge($this->headers($path, 'POST', $body), ['Content-Type' => 'application/json'])), $body)->assertOk();
        }
        $this->assertNull($lead->fresh());
        $this->assertNull($other->fresh());
        $this->assertSame(2, DB::table('lead_sync_events')->where('type', 'lead.deleted')->count());
    }

    public function test_expirace_kurzoru_rate_limit_a_omezeni_velikosti(): void
    {
        $this->feed('?generation='.(string) Str::uuid())->assertGone();
        $this->feed('?after=9999')->assertGone();
        config(['leads_integration.requests_per_minute' => 1]);
        \Illuminate\Support\Facades\RateLimiter::clear('leads:rate:'.$this->identity->id);
        $this->feed()->assertOk();
        $this->feed()->assertStatus(429);
        config(['leads_integration.requests_per_minute' => 100, 'leads_integration.max_response_bytes' => 1]);
        $this->feed()->assertStatus(413);
    }

    public function test_okamzite_odstraneni_pii_z_journalu_nevyzaduje_zapnutou_integraci(): void
    {
        $lead = $this->lead();
        $this->feed()->assertOk();
        config(['leads_integration.enabled' => false]);
        app(LeadJournal::class)->forget([$lead->id]);
        $this->assertSame('{}', DB::table('lead_sync_events')->where('id', $lead->id)->value('payload'));
    }

    public function test_rotace_nemeni_kurzor_ale_stary_klic_nefunguje(): void
    {
        $path = '/api/integrations/leads/v1/changes';
        $headers = $this->headers($path);
        $this->identity->update(['secret' => bin2hex(random_bytes(32))]);
        $this->getJson('https://localhost'.$path, $headers)->assertUnauthorized();
        $this->feed()->assertOk();
        $this->assertArrayNotHasKey('secret', $this->identity->toArray());
    }
}
