<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeliverContactMessage;
use App\Jobs\FixtureAuditStep;
use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditRunner;
use App\Modules\Audit\CategoryRegistry;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Crawling\ResourceFetcher;
use App\Modules\Leads\ContactMail;
use App\Modules\Leads\ContactMessage;
use App\Modules\Leads\EmailIdentity;
use App\Modules\Leads\Lead;
use App\Modules\Leads\LocalMailPolicy;
use App\Modules\Leads\PrivacyErasure;
use App\Modules\Leads\ReportVerification;
use App\Modules\Reports\ReportDataBuilder;
use App\Modules\Reports\ReportRetention;
use App\Modules\Reports\ReportToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PublicReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['public_reports.fixtures_enabled' => true]);
        Queue::fake();
        Mail::fake();
        Http::fake();
    }

    private function audit(bool $complete = true, array $categories = ['technical', 'seo']): Audit
    {
        $audit = app(FixtureAudit::class)->create($categories, hash('sha256', (string) Str::uuid()));
        if ($complete) {
            while (app(FixtureAudit::class)->step($audit->id)) {
            }
        }
        return $audit->fresh();
    }

    private function requestLink(Audit $audit, string $email = 'prijemce@example.test', bool $marketing = false): string
    {
        $this->post('/report/'.$audit->report_token.'/email', ['email' => $email, 'marketing_consent' => $marketing])->assertRedirect('/report/'.$audit->report_token);
        $message = ContactMessage::latest('created_at')->firstOrFail();
        return basename(parse_url($message->payload['url'], PHP_URL_PATH));
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('fixture'), 'two_factor_confirmed_at' => now()]);
    }

    public function test_kategorie_odpovidaji_pravidlum_a_nejsou_pevne_tri(): void
    {
        $areas = app(CategoryRegistry::class)->all();
        $this->assertSame(53, $areas['technical']['count']);
        $this->assertSame(65, $areas['seo']['count']);
        $this->assertSame(62, $areas['aeo']['count']);
        $this->assertTrue($areas['aeo']['available']);
        config(['public_reports.categories.extra' => ['label' => 'Budoucí oblast', 'description' => 'Později', 'icon' => 'search', 'available' => false]]);
        $this->assertCount(4, app(CategoryRegistry::class)->all());
        $this->get('/')->assertOk()->assertSee('Připravujeme')->assertSee('65 pravidel');
    }

    public function test_verejne_api_validuje_ale_nikdy_nevola_crawler(): void
    {
        $fetcher = $this->createMock(ResourceFetcher::class);
        $fetcher->expects($this->never())->method('fetch');
        $this->app->instance(ResourceFetcher::class, $fetcher);
        config(['audit.public_enabled' => true, 'crawler.enabled' => true, 'audit_pipeline.enabled' => true]);
        $this->postJson('/audits', ['url' => 'https://example.com', 'categories' => ['seo']])->assertStatus(503);
        $this->postJson('/audits', ['url' => 'https://example.com', 'categories' => ['seo']])->assertStatus(503);
        $this->postJson('/audits', ['url' => 'https://www.ALLIMEDIA.cz.', 'categories' => ['seo']])->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->postJson('/audits', ['url' => 'http://127.0.0.1', 'categories' => ['seo']])->assertUnprocessable();
        $this->postJson('/audits', ['url' => 'https://example.com', 'categories' => ['seo', 'technical', 'aeo']])->assertUnprocessable()->assertJsonValidationErrors('categories');
        $this->postJson('/audits', ['url' => 'https://example.com', 'categories' => ['aeo']])->assertStatus(503);
        $this->postJson('/audits', ['url' => 'https://example.com', 'categories' => ['seo'], 'website' => 'bot'])->assertUnprocessable();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('audits', 0);
    }

    public function test_fixture_formular_je_vyvojovy_deduplikovany_a_bez_site(): void
    {
        $this->get('/')->assertOk();
        $key = session('audit_request_key');
        $this->withSession(['audit_form_issued_at' => time() - 3]);
        $data = ['categories' => ['technical', 'seo'], 'request_key' => $key];
        $first = $this->post('/vyvoj/ukazkovy-audit', $data)->assertRedirect();
        $this->post('/vyvoj/ukazkovy-audit', $data)->assertRedirect($first->headers->get('Location'));
        $this->assertDatabaseCount('audits', 1);
        Queue::assertPushed(FixtureAuditStep::class, 1);
        $this->post('/vyvoj/ukazkovy-audit', [...$data, 'request_key' => str_repeat('a', 64)])->assertUnprocessable();
        $this->app->instance('env', 'production');
        $csrf = session()->token();
        $this->withSession(['_token' => $csrf])->post('/vyvoj/ukazkovy-audit', [...$data, '_token' => $csrf])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_fixture_spousti_pravidla_nikoli_interni_runner_a_stavy_jsou_skutecne(): void
    {
        $audit = $this->audit(false);
        $path = '/report/'.$audit->report_token.'/status';
        $this->getJson($path)->assertOk()->assertJsonPath('status', 'queued')->assertJsonPath('pages_processed', 0)->assertJsonMissingPath('percent');
        $this->assertFalse(app(AuditRunner::class)->step($audit->id));
        $this->assertSame('queued', $audit->fresh()->status);
        app(FixtureAudit::class)->step($audit->id);
        $this->getJson($path)->assertJsonPath('status', 'running')->assertJsonPath('pages_processed', 1);
        app(FixtureAudit::class)->step($audit->id);
        $this->getJson($path)->assertJsonPath('label', 'Zpracovávání výsledků');
        app(FixtureAudit::class)->step($audit->id);
        $this->assertDatabaseCount('audit_checks', 214);
        $this->getJson($path)->assertJsonPath('terminal', true)->assertJsonPath('pages_processed', 2);
        $this->assertSame(0, $audit->fresh()->requests_reserved);
    }

    public function test_nahled_backend_nepreda_dukazy_soukrome_url_ani_ctvrty_nalez(): void
    {
        $audit = $this->audit();
        DB::table('audit_checks')->insert(['id' => (string) Str::uuid(), 'audit_id' => $audit->id, 'rule_key' => 'zz.private', 'category' => 'seo', 'status' => 'warning', 'severity' => 'low',
            'evidence' => json_encode(['reason' => 'SOUKROMY_DUKAZ']), 'explanation' => 'SOUKROMY_CTVRTY_NALEZ', 'recommendation' => 'SOUKROMA_OPRAVA', 'rules_version' => '4.1.0', 'created_at' => now(), 'updated_at' => now()]);
        $response = $this->get('/report/'.$audit->report_token)->assertOk()->assertSee('Veřejný náhled reportu')->assertSee('Ukázkový report z lokálních testovacích dat.');
        foreach (['SOUKROMY_DUKAZ', 'SOUKROMY_CTVRTY_NALEZ', 'SOUKROMA_OPRAVA', 'Detekované technologie', 'Technický údaj'] as $private) {
            $response->assertDontSee($private);
        }
        $preview = app(ReportDataBuilder::class)->preview($audit);
        $this->assertLessThanOrEqual(3, count($preview->findings));
        $raw = json_encode($preview);
        foreach (['evidence', 'normalized_url', 'public_token_hash', 'report_token', 'analysis', 'email'] as $key) {
            $this->assertStringNotContainsString('"'.$key.'"', $raw);
        }
        $this->get('/report/'.$audit->id)->assertNotFound();
        $this->getJson('/report/'.str_repeat('b', 64).'/status')->assertNotFound();
        $response->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_selhani_fixture_ma_pravdivy_stav_a_neobnovi_expiraci(): void
    {
        $empty = $this->audit(false);
        (new FixtureAuditStep($empty->id))->failed(new \RuntimeException('INTERNI_DETAIL'));
        $this->getJson('/report/'.$empty->report_token.'/status')->assertJsonPath('status', 'failed')->assertJsonPath('terminal', true)->assertDontSee('INTERNI_DETAIL');
        $partial = $this->audit(false);
        app(FixtureAudit::class)->step($partial->id);
        (new FixtureAuditStep($partial->id))->failed(null);
        $this->getJson('/report/'.$partial->report_token.'/status')->assertJsonPath('status', 'partial')->assertJsonPath('pages_processed', 1);
        $expired = $this->audit(false);
        $expired->update(['expires_at' => now()->subMinute()]);
        app(ReportRetention::class)->expire($expired);
        (new FixtureAuditStep($expired->id))->failed(null);
        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertDatabaseMissing('audit_checks', ['audit_id' => $expired->id]);
    }

    public function test_odeslani_odkazu_samo_neodemkne_a_token_je_hashovany_jednorazovy(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit);
        $lead = Lead::firstOrFail();
        $this->assertSame(ReportToken::hash($token), $lead->verification_token_hash);
        $this->assertNotSame($token, $lead->verification_token_hash);
        $this->assertFalse($lead->marketing_consent);
        $this->assertStringNotContainsString('prijemce@example.test', DB::table('leads')->value('email'));
        $this->assertStringNotContainsString($token, DB::table('contact_messages')->value('payload'));
        $this->get('/overeni/'.$token)->assertOk();
        $this->assertNull($lead->fresh()->verified_at);
        $this->get('/report/'.$audit->report_token)->assertSee('Veřejný náhled reportu')->assertDontSee('Detekované technologie');
        $this->post('/overeni/'.$token)->assertRedirect('/report/'.$audit->report_token);
        $this->assertNotNull($lead->fresh()->verified_at);
        $this->assertNull($lead->fresh()->verification_token_hash);
        $this->get('/report/'.$audit->report_token)->assertOk()->assertSee('Úplný report')->assertSee('Detekované technologie');
        $this->post('/overeni/'.$token)->assertStatus(410);
        $this->assertDatabaseCount('report_access_grants', 1);
        $this->assertTrue($audit->fresh()->expires_at->equalTo($audit->completed_at->addDays(14)));
        $this->assertDatabaseCount('lead_consents', 0);
        $this->assertFalse($lead->fresh()->marketing_consent);
    }

    public function test_soukromy_grant_plati_pouze_pro_jeden_report_a_lze_jej_zamknout(): void
    {
        $one = $this->audit();
        $two = $this->audit();
        $token = $this->requestLink($one);
        $this->post('/overeni/'.$token)->assertRedirect();
        $this->get('/report/'.$one->report_token)->assertSee('Úplný report');
        $this->get('/report/'.$two->report_token)->assertSee('Veřejný náhled reportu')->assertDontSee('Detekované technologie');
        $this->post('/report/'.$one->report_token.'/lock')->assertRedirect();
        $this->get('/report/'.$one->report_token)->assertSee('Veřejný náhled reportu');
        $this->assertDatabaseCount('report_access_grants', 0);
        $this->withSession(['report_grants.'.$one->id => $token])->get('/report/'.$one->report_token)->assertSee('Veřejný náhled reportu');
    }

    public function test_marketing_je_dobrovolny_a_dukaz_pouziva_zneni_z_okamziku_zadosti(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit, marketing: true);
        $version = config('public_reports.consent_version');
        $text = config('public_reports.consent_text');
        $this->assertFalse(Lead::firstOrFail()->marketing_consent);
        config(['public_reports.consent_version' => 'pozdejsi-verze', 'public_reports.consent_text' => 'Změněné znění']);
        $this->get('/overeni/'.$token)->assertOk()->assertSee($text)->assertSee($version)->assertDontSee('Změněné znění');
        $this->post('/overeni/'.$token, ['confirm_marketing_consent' => true, 'consent_version' => $version])->assertRedirect();
        $lead = Lead::firstOrFail();
        $this->assertTrue($lead->marketing_consent);
        $this->assertSame($version, $lead->consent_version);
        $this->assertDatabaseHas('lead_consents', ['lead_id' => $lead->id, 'version' => $version, 'text' => $text]);
        $this->assertTrue($lead->retention_until->equalTo($lead->verified_at->addDays(180)));
    }

    public function test_opakovane_overeni_neprodluzi_report_ani_retenci_kontaktu(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit);
        $this->post('/overeni/'.$token)->assertRedirect();
        $expires = $audit->fresh()->expires_at;
        $retention = Lead::firstOrFail()->retention_until;
        $this->travel(2)->days();
        $second = $this->requestLink($audit);
        $this->post('/overeni/'.$second)->assertRedirect();
        $this->assertTrue($audit->fresh()->expires_at->equalTo($expires));
        $this->assertTrue(Lead::firstOrFail()->retention_until->equalTo($retention));
        $this->assertDatabaseCount('report_access_grants', 1);
    }

    public function test_cizi_zadatel_nemuze_prijemci_podsouvat_marketingovy_souhlas(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit, marketing: true);
        $this->post('/overeni/'.$token)->assertRedirect();
        $this->assertFalse(Lead::firstOrFail()->marketing_consent);
        $this->assertDatabaseCount('lead_consents', 0);
        $this->get('/report/'.$audit->report_token)->assertSee('Úplný report');
    }

    public function test_odesilaci_limit_je_spolecny_zamek_a_host_neovlivni_emailovy_odkaz(): void
    {
        $audit = $this->audit();
        $lock = \Illuminate\Support\Facades\Cache::lock('contact:delivery-limits', 5);
        $this->assertTrue($lock->get());
        $this->post('/report/'.$audit->report_token.'/email', ['email' => 'adresa@example.test'])->assertRedirect();
        $this->assertDatabaseCount('leads', 0);
        $lock->release();
        $this->withHeaders(['Host' => 'podvrzeny.example'])->post('/report/'.$audit->report_token.'/email', ['email' => 'adresa@example.test'])->assertRedirect();
        $url = ContactMessage::firstOrFail()->payload['url'];
        $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/overeni/', $url);
        $this->assertStringNotContainsString('podvrzeny.example', $url);
    }

    public function test_raw_nginx_logy_neukladaji_uri_a_maily_se_neloguji(): void
    {
        $nginx = file_get_contents(base_path('docker/nginx/default.conf'));
        $this->assertStringContainsString('access_log off;', $nginx);
        $this->assertStringContainsString('error_log /dev/null;', $nginx);
        config(['mail.default' => 'log']);
        $this->assertFalse(app(LocalMailPolicy::class)->allowed());
    }

    public function test_necekana_chyba_neunikne_do_odpovedi_ani_protokolu(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        \Illuminate\Support\Facades\Route::get('/overeni/test/fault', static fn () => throw new \RuntimeException('TAJNY_TOKEN prijemce@example.test'));
        config(['app.debug' => true]);
        $this->get('/overeni/test/fault')->assertStatus(500)->assertDontSee('TAJNY_TOKEN')->assertDontSee('prijemce@example.test');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $message === 'protected_request_error'
            && array_keys($context) === ['correlation_id', 'error_type'] && $context['error_type'] === 'RuntimeException');
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('error');
    }

    public function test_ruzna_verejna_rozhrani_nesdileji_minutovy_citac(): void
    {
        $audit = $this->audit();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/report/'.$audit->report_token.'/email', ['email' => 'prijemce@example.test'])->assertRedirect();
        }
        $this->get('/')->assertOk();
        $key = session('audit_request_key');
        $this->withSession(['audit_form_issued_at' => time() - 3])->post('/vyvoj/ukazkovy-audit', ['categories' => ['seo'], 'request_key' => $key])->assertRedirect();
    }

    public function test_stary_nahrazeny_prosly_nebo_cizi_token_neodemkne(): void
    {
        $audit = $this->audit();
        $old = $this->requestLink($audit);
        $new = $this->requestLink($audit);
        $this->post('/overeni/'.$old)->assertStatus(410);
        $this->travel(31)->minutes();
        $this->post('/overeni/'.$new)->assertStatus(410);
        $this->post('/overeni/'.str_repeat('c', 64))->assertStatus(410);
        $this->assertDatabaseCount('report_access_grants', 0);
        $this->get('/report/'.$audit->report_token)->assertSee('Veřejný náhled reportu');
    }

    public function test_enumerace_ma_stejnou_odpoved_a_omezeni_emailu_je_hmacovane(): void
    {
        $audit = $this->audit();
        for ($i = 0; $i < 6; $i++) {
            $this->post('/report/'.$audit->report_token.'/email', ['email' => 'opakovana@example.test'])->assertRedirect()->assertSessionHas('status', ReportVerification::MESSAGE);
        }
        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseCount('contact_messages', 1);
        $this->post('/report/'.$audit->report_token.'/email', ['email' => 'nova@example.test'])->assertRedirect()->assertSessionHas('status', ReportVerification::MESSAGE);
        $this->assertDatabaseCount('leads', 1);
        $this->get('/report/'.$audit->report_token)->assertDontSee('opakovana@example.test');
        $this->assertSame(EmailIdentity::hash('OPAKOVANA@example.test'), EmailIdentity::hash('opakovana@example.test'));
        $this->assertStringNotContainsString('opakovana', Lead::firstOrFail()->email_hash);
    }

    public function test_middleware_rate_limit_a_validace_emailu(): void
    {
        $audit = $this->audit();
        $path = '/report/'.$audit->report_token.'/email';
        $this->postJson($path, ['email' => "x@example.test\r\nBcc: obet@example.test"])->assertUnprocessable();
        for ($i = 0; $i < 9; $i++) {
            $this->post($path, ['email' => 'adresa'.$i.'@example.test'])->assertRedirect();
        }
        $this->post($path, ['email' => 'dalsi@example.test'])->assertTooManyRequests();
    }

    public function test_mail_job_ma_jen_uuid_odesle_jednou_a_smaze_sifrovany_payload(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit);
        $message = ContactMessage::firstOrFail();
        $job = new DeliverContactMessage($message->id);
        $serialized = serialize($job);
        $this->assertStringNotContainsString($token, $serialized);
        $this->assertStringNotContainsString('prijemce@example.test', $serialized);
        $job->handle(app(LocalMailPolicy::class));
        $job->handle(app(LocalMailPolicy::class));
        Mail::assertSent(ContactMail::class, 1);
        Mail::assertSent(ContactMail::class, static fn (ContactMail $mail): bool => str_ends_with($mail->verificationUrl, $token) && $mail->hasTo('prijemce@example.test'));
        $this->assertNull($message->fresh()->payload);
        $this->assertSame('sent', $message->fresh()->status);
    }

    public function test_produkce_a_cizi_smtp_jsou_fail_closed(): void
    {
        $audit = $this->audit();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.cizi.example', 'mail.mailers.smtp.port' => 587]);
        $this->post('/report/'.$audit->report_token.'/email', ['email' => 'adresa@example.test'])->assertRedirect()->assertSessionHas('status', ReportVerification::MESSAGE);
        $this->assertDatabaseCount('leads', 0);
        $this->app->instance('env', 'production');
        config(['mail.mailers.smtp.host' => 'mailpit', 'mail.mailers.smtp.port' => 1025, 'mail.mailers.smtp.url' => null]);
        $this->assertFalse(app(LocalMailPolicy::class)->allowed());
        $this->assertFalse(FixtureAudit::enabled());
        Mail::assertNothingSent();
    }

    public function test_expirace_vycisti_soubory_tokeny_a_vysledky_ale_ne_overeny_kontakt(): void
    {
        Storage::fake('local');
        $audit = $this->audit();
        $token = $this->requestLink($audit);
        $this->post('/overeni/'.$token)->assertRedirect();
        $key = 'audits/'.$audit->id.'/report.pdf';
        Storage::disk('local')->put($key, 'test');
        DB::table('audit_assets')->insert(['id' => (string) Str::uuid(), 'audit_id' => $audit->id, 'type' => 'pdf', 'private_key' => $key, 'mime' => 'application/pdf', 'size' => 4, 'expires_at' => $audit->fresh()->expires_at, 'created_at' => now(), 'updated_at' => now()]);
        $this->travel(15)->days();
        $this->get('/report/'.$audit->report_token)->assertStatus(410)->assertSee('Platnost reportu vypršela');
        $this->artisan('app:maintain-audits')->assertSuccessful();
        $this->artisan('app:maintain-audits')->assertSuccessful();
        foreach (['audit_pages', 'audit_checks', 'audit_assets', 'report_access_grants', 'contact_messages'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Storage::disk('local')->assertMissing($key);
        $this->assertDatabaseCount('leads', 1);
        $this->assertSame('expired', Lead::firstOrFail()->report_status);
        $this->assertSame('[odstraněno]', $audit->fresh()->host);
        $this->travel(16)->days();
        $this->artisan('app:maintain-audits')->assertSuccessful();
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_dokonceni_zahaji_48_hodin_a_expirace_nejde_obnovit(): void
    {
        $audit = $this->audit(false);
        $this->travel(1)->hours();
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        $audit->refresh();
        $this->assertTrue($audit->expires_at->equalTo($audit->completed_at->addHours(48)));
        $token = $this->requestLink($audit);
        $this->travel(49)->hours();
        app(ReportRetention::class)->expire($audit);
        $this->post('/overeni/'.$token)->assertStatus(410);
        $this->assertFalse(app(FixtureAudit::class)->step($audit->id));
        $this->assertDatabaseCount('audit_checks', 0);
        $this->assertDatabaseCount('report_access_grants', 0);
    }

    public function test_vymaz_vyzaduje_dokaz_emailu_a_odstrani_i_granty_a_souhlasy(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit, marketing: true);
        $this->post('/overeni/'.$token, ['confirm_marketing_consent' => true, 'consent_version' => config('public_reports.consent_version')])->assertRedirect();
        app(PrivacyErasure::class)->request('prijemce@example.test', '127.0.0.1');
        $message = ContactMessage::whereNotNull('privacy_request_id')->firstOrFail();
        $erasure = basename(parse_url($message->payload['url'], PHP_URL_PATH));
        $this->get('/soukromi/vymaz/'.$erasure)->assertOk();
        $this->assertDatabaseCount('leads', 1);
        $this->post('/soukromi/vymaz/'.$erasure)->assertOk()->assertSee('Žádost byla zpracována');
        $this->post('/soukromi/vymaz/'.$erasure)->assertStatus(410);
        foreach (['leads', 'lead_consents', 'report_access_grants', 'contact_messages', 'privacy_requests'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->get('/report/'.$audit->report_token)->assertSee('Veřejný náhled reportu');
        $this->assertDatabaseCount('audit_checks', 308);
    }

    public function test_mfa_administrace_filtry_strankovani_a_verejna_izolace(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit);
        $this->post('/overeni/'.$token)->assertRedirect();
        $this->get('/admin/leads')->assertRedirect('/login');
        $viewer = User::factory()->create();
        $this->actingAs($viewer)->get('/admin/leads')->assertForbidden();
        $owner = $this->owner();
        $this->actingAs($owner)->get('/admin/leads')->assertRedirect('/admin/security');
        $this->withSession($this->mfaSession($owner))->get('/admin/leads?q=PRIjemce@example.test&verified=yes&marketing=no')->assertOk()->assertSee('prijemce@example.test')->assertSee('Otevřít audit');
        $this->get('/admin/leads?q=nenalezeno@example.test')->assertOk()->assertDontSee('prijemce@example.test');
        $this->get('/admin/reports/'.$audit->id)->assertOk()->assertSee('Detekované technologie');
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'leads.viewed']);
        $this->assertStringNotContainsString('prijemce@example.test', json_encode(DB::table('admin_audit_logs')->get()));
        for ($i = 0; $i < 21; $i++) {
            Lead::create(['audit_id' => $audit->id, 'email' => 'kontakt'.$i.'@example.test', 'email_hash' => EmailIdentity::hash('kontakt'.$i.'@example.test'), 'domain' => 'ukazka.example.com', 'categories' => ['seo'], 'report_status' => 'completed', 'retention_until' => now()->addDay()]);
        }
        $this->get('/admin/leads')->assertOk()->assertSee('Strana 1 z 2');
        $this->get('/admin/leads?page=2')->assertOk()->assertSee('Strana 2 z 2');
        $this->get('/admin/leads?from=2026-10-10&to=2026-10-01')->assertRedirect();
    }

    public function test_nahled_escapuje_xss_a_neobsahuje_osobni_udaje(): void
    {
        $audit = $this->audit();
        $token = $this->requestLink($audit);
        $payload = '<img src="https://cizi.example/steal" onerror="alert(1)">';
        DB::table('audit_checks')->where('audit_id', $audit->id)->update(['status' => 'warning', 'explanation' => $payload, 'recommendation' => $payload]);
        $response = $this->get('/report/'.$audit->report_token)->assertOk()->assertSee($payload)->assertDontSee($payload, false)->assertDontSee('prijemce@example.test')->assertDontSee($token);
        $response->assertDontSee('href="https://cizi.example', false);
        $status = $this->getJson('/report/'.$audit->report_token.'/status')->assertOk()->json();
        $this->assertEqualsCanonicalizing(['status', 'label', 'pages_processed', 'pages_discovered', 'fixture', 'terminal'], array_keys($status));
    }
}
