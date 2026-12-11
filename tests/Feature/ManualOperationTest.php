<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Manual\ManualRegistry;
use App\Modules\Manual\ManualRequest;
use App\Modules\Manual\ManualSource;
use App\Modules\Manual\ManualWorkflow;
use App\Modules\Manual\SignedTransfer;
use App\Modules\Reports\ReportToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ManualOperationTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    private ManualSource $source;
    private string $keypair;
    private string $registry;
    private \Illuminate\Queue\QueueManager $queues;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = storage_path('framework/testing/manual-'.Str::uuid().'.json');
        config(['manual.registry_path' => $this->registry]);
        config(['cache.prefix' => 'manual-test:'.Str::uuid().':']);
        config(['audit_pipeline.quota_prefix' => 'manual-unit:{'.Str::uuid().'}:']);
        $this->owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $this->keypair = sodium_crypto_sign_keypair();
        $this->source = app(SignedTransfer::class)->pair($this->owner, (string) Str::uuid(), 'Izolovaný WordPress', base64_encode(sodium_crypto_sign_publickey($this->keypair)));
        Http::preventStrayRequests();
        $this->queues = app('queue');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        if (is_file($this->registry)) {
            unlink($this->registry);
        }
        parent::tearDown();
    }

    private function payload(): array
    {
        return ['schema' => 'allimedia.manual.requests.1', 'source_id' => $this->source->id, 'created_at' => now()->toIso8601String(), 'expires_at' => now()->addDay()->toIso8601String(),
            'requests' => [['id' => (string) Str::uuid(), 'domain' => 'example.com', 'packages' => ['technical', 'seo', 'aeo'], 'created_at' => now()->subMinutes(5)->toIso8601String(), 'verified_at' => now()->subMinute()->toIso8601String(), 'retention_until' => now()->addDays(14)->toIso8601String()]], 'erased' => []];
    }

    private function signed(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return json_encode(['payload' => $json, 'key_id' => hash('sha256', sodium_crypto_sign_publickey($this->keypair)), 'signature' => base64_encode(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($this->keypair)))], JSON_THROW_ON_ERROR);
    }

    private function import(array $payload): ManualRequest
    {
        app(SignedTransfer::class)->import($this->source, $this->signed($payload), false);
        return ManualRequest::where('source_id', $this->source->id)->where('request_id', $payload['requests'][0]['id'])->firstOrFail();
    }

    public function test_import_nepotrebuje_email_nevola_api_nezarazuje_job_a_je_idempotentni(): void
    {
        $payload = $this->payload();
        $this->import($payload);
        $this->assertSame(0, app(SignedTransfer::class)->import($this->source, $this->signed($payload), false));
        $this->assertDatabaseCount('manual_requests', 1);
        $this->assertDatabaseCount('audits', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertArrayNotHasKey('email', ManualRequest::first()->getAttributes());
    }

    public function test_pristup_vyzaduje_vlastnika_a_aktualni_mfa(): void
    {
        $this->get('/admin/manual')->assertRedirect('/login');
        $this->actingAs($this->owner)->get('/admin/manual')->assertRedirect('/admin/security');
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->get('/admin/manual')->assertOk()->assertSee('Ruční audity');
        $item = $this->import($this->payload());
        $other = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('OTHER'), 'two_factor_confirmed_at' => now()]);
        $this->get('/admin/manual/requests/'.$item->id)->assertOk()->assertSee('Schválení cíle')->assertSee('Aktuální sdílené kvóty');
        $this->actingAs($other)->withSession($this->mfaSession($other))->get('/admin/manual/requests/'.$item->id)->assertNotFound();
    }

    public function test_http_import_neaktivuje_crawler_a_odmita_podvrzeny_podpis(): void
    {
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        $payload = $this->payload();
        $file = UploadedFile::fake()->createWithContent('requests.json', $this->signed($payload));
        $this->post('/admin/manual/import', ['source_id' => $this->source->id, 'file' => $file])->assertRedirect('/admin/manual');
        $bad = json_decode($this->signed($payload), true);
        $bad['payload'] = str_replace('example.com', 'attacker.com', $bad['payload']);
        $this->postJson('/admin/manual/import', ['source_id' => $this->source->id, 'file' => UploadedFile::fake()->createWithContent('bad.json', json_encode($bad))])->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_whitelist_casu_struktury_oblasti_a_chranenych_adres(): void
    {
        foreach (['schema', 'domain', 'packages', 'email', 'expired', 'future', 'duplicate', 'nested', 'excessive', 'userinfo', 'private', 'protected', 'unverified', 'unknown', 'uppercase_id', 'uppercase_erasure'] as $case) {
            $payload = $this->payload();
            switch ($case) {
                case 'schema': $payload['schema'] = 'wrong';
                    break;
                case 'domain': $payload['requests'][0]['domain'] = "x.com/' OR 1=1 --";
                    break;
                case 'packages': $payload['requests'][0]['packages'] = ['paid_ai'];
                    break;
                case 'email': $payload['requests'][0]['email'] = 'forbidden@example.test';
                    break;
                case 'expired': $payload['expires_at'] = now()->subSecond()->toIso8601String();
                    break;
                case 'future': $payload['created_at'] = now()->addHour()->toIso8601String();
                    break;
                case 'duplicate': $payload['requests'][] = $payload['requests'][0];
                    break;
                case 'nested': $payload['requests'][0]['packages'] = [['seo']];
                    break;
                case 'excessive': $payload['requests'][0]['retention_until'] = now()->addDays(15)->toIso8601String();
                    break;
                case 'userinfo': $payload['requests'][0]['domain'] = 'user:password@example.com';
                    break;
                case 'private': $payload['requests'][0]['domain'] = '127.0.0.1';
                    break;
                case 'protected': $payload['requests'][0]['domain'] = 'allimedia.cz';
                    break;
                case 'unverified': $payload['requests'][0]['verified_at'] = null;
                    break;
                case 'unknown': $payload['surprise'] = 'not_allowed';
                    break;
                case 'uppercase_id': $payload['requests'][0]['id'] = 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA';
                    break;
                case 'uppercase_erasure': $payload['erased'] = ['AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA'];
                    break;
            }
            try {
                app(SignedTransfer::class)->import($this->source, $this->signed($payload), false);
                $this->fail('Neplatná varianta přijata: '.$case);
            } catch (\Illuminate\Validation\ValidationException|HttpException|\App\Modules\Crawling\CrawlFailure|\InvalidArgumentException) {
                $this->assertDatabaseCount('manual_requests', 0);
            }
        }
    }

    public function test_zmeneny_duplicitni_import_neprepise_puvodni_data(): void
    {
        $payload = $this->payload();
        $item = $this->import($payload);
        $payload['requests'][0]['domain'] = 'other.example.com';
        $this->expectException(HttpException::class);
        try {
            app(SignedTransfer::class)->import($this->source, $this->signed($payload), false);
        } finally {
            $this->assertSame('example.com', $item->fresh()->domain);
        }
    }

    public function test_live_start_je_vypnuty_a_chybi_potvrzeni_opravneni(): void
    {
        $item = $this->import($this->payload());
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        $this->postJson('/admin/manual/requests/'.$item->id.'/start', [])->assertUnprocessable();
        $this->postJson('/admin/manual/requests/'.$item->id.'/start', ['confirm_authority' => true, 'confirm_scope' => true])->assertServiceUnavailable();
        $this->assertDatabaseCount('audits', 0);
        Queue::assertNothingPushed();
    }

    public function test_vymaz_a_sql_obnova_neobnovi_pristup_ani_duplicitni_import(): void
    {
        $payload = $this->payload();
        $item = $this->import($payload);
        $sourceBefore = $this->source->getAttributes();
        $itemBefore = $item->getAttributes();
        $erasures = $this->payload();
        $erasures['requests'] = [];
        $erasures['erased'] = [$item->request_id];
        app(SignedTransfer::class)->import($this->source, $this->signed($erasures), true);
        $this->assertDatabaseCount('manual_requests', 0);
        DB::table('manual_sources')->where('id', $this->source->id)->update($sourceBefore);
        DB::table('manual_requests')->insert($itemBefore);
        $this->source->refresh();
        $this->assertFalse(app(ManualRegistry::class)->fresh($this->source));
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->get('/admin/manual/requests/'.$item->id)->assertServiceUnavailable();
        app(ManualRegistry::class)->recover($this->source, now()->subHour()->toIso8601String());
        $this->source->refresh();
        $this->assertDatabaseCount('manual_requests', 0);
        $this->assertSame(0, app(SignedTransfer::class)->import($this->source, $this->signed($payload), false));
        $this->assertStringNotContainsString('example.com', file_get_contents($this->registry));
    }

    public function test_prilis_stara_zaloha_a_ztraceny_registr_jsou_blokovane(): void
    {
        try {
            app(ManualRegistry::class)->recover($this->source, now()->subDays(8)->toIso8601String());
            $this->fail('Stará záloha přijatá.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        unlink($this->registry);
        $this->assertFalse(app(ManualRegistry::class)->fresh($this->source));
        $this->expectException(HttpException::class);
        app(SignedTransfer::class)->pair($this->owner, (string) Str::uuid(), 'Nelze obnovit tajně', base64_encode(sodium_crypto_sign_publickey($this->keypair)));
    }

    public function test_retence_odstrani_podklady_a_zadny_export_neobsahuje_tajemstvi(): void
    {
        $item = $this->import($this->payload());
        $item->update(['retention_until' => now()->subSecond()]);
        app(ManualRegistry::class)->prune();
        $this->assertDatabaseCount('manual_requests', 0);
        $signature = app(SignedTransfer::class)->sign(['schema' => 'test']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($signature['signature']), $signature['payload'], base64_decode(app(SignedTransfer::class)->publicKey())));
        $this->assertStringNotContainsString((string) config('app.key'), json_encode($signature));
    }

    public function test_manualni_shrnuti_je_oddelene_sifrovane_a_neprepisuje_skore(): void
    {
        $this->withoutVite();
        $item = $this->import($this->payload());
        $token = ReportToken::generate();
        $audit = Audit::create(['user_id' => $this->owner->id, 'host' => $item->domain, 'normalized_url' => 'https://'.$item->domain.'/', 'public_token_hash' => ReportToken::hash($token), 'report_token' => $token,
            'mode' => 'internal', 'status' => 'completed', 'categories' => $item->packages, 'scope' => ['max_pages' => 5, 'max_depth' => 2, 'hostname' => $item->domain], 'rules_version' => '7.1.0', 'score_version' => 'not_implemented', 'public_preview_enabled' => false, 'completed_at' => now(), 'expires_at' => now()->addHours(48)]);
        $item->update(['audit_id' => $audit->id]);
        app(ManualWorkflow::class)->review($item, $this->owner, '<script>nedůvěryhodný prostý text</script>', 'Chybí HTTP data i browser. Tento prázdný report není klientským měřením.');
        $this->assertStringNotContainsString('<script>', DB::table('manual_requests')->where('id', $item->id)->value('client_summary'));
        $this->assertSame('8.0.0', $audit->fresh()->score_version);
        $manifest = app(ManualWorkflow::class)->manifest($item->fresh(), $this->owner, null);
        $data = json_decode($manifest['payload'], true);
        $this->assertSame($item->request_id, $data['request_id']);
        $this->assertSame(['technical', 'seo', 'aeo'], $data['packages']);
        foreach ($data['scores'] as $score) {
            $this->assertNull($score['value']);
        }
        $this->assertStringNotContainsString('<script>', json_encode($manifest));
        $this->assertNull($data['pdf_sha256']);
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        $this->get(route('admin.reports.show', $audit))->assertOk();
        $this->get(route('admin.pdf.show', $audit))->assertOk();
        $this->post(route('admin.manual.manifest', $item))->assertOk();

        $other = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('OTHER'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($other)->withSession($this->mfaSession($other))->get('/admin/reports/'.$audit->id)->assertNotFound();
        $this->postJson(route('admin.manual.manifest', $item))->assertNotFound();
    }

    public function test_vyslovne_lokalni_spusteni_pouzije_stavajici_pipeline_a_neotevre_verejny_audit(): void
    {
        $item = $this->import($this->payload());
        config(['manual.live_enabled' => true, 'crawler.enabled' => true, 'audit_pipeline.enabled' => true]);
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        app(\App\Modules\Manual\ManualApproval::class)->approve($item, $this->owner, 'consent', 'Souhlas vlastníka pro lokální test, bez externích požadavků.');
        $this->post('/admin/manual/requests/'.$item->id.'/start', ['confirm_authority' => true, 'confirm_scope' => true])->assertRedirect();
        $item->refresh();
        $audit = Audit::findOrFail($item->audit_id);
        $this->assertSame(['technical', 'seo', 'aeo'], $audit->categories);
        $this->assertSame('example.com', $audit->scope['hostname']);
        $this->assertFalse($audit->public_preview_enabled);
        $this->postJson('/admin/manual/requests/'.$item->id.'/start', ['confirm_authority' => true, 'confirm_scope' => true])->assertStatus(409);
        $this->postJson('/audits', ['url' => 'https://example.com/', 'categories' => ['seo']])->assertServiceUnavailable();
        app(\App\Modules\Audit\AuditLifecycle::class)->finish($audit, 'cancelled');
        Http::assertNothingSent();
    }

    public function test_obnoveny_rucni_report_je_uzavreny_bez_mazani_pri_http_cteni(): void
    {
        $item = $this->import($this->payload());
        $token = ReportToken::generate();
        $audit = Audit::create(['user_id' => $this->owner->id, 'host' => $item->domain, 'normalized_url' => 'https://'.$item->domain.'/', 'public_token_hash' => ReportToken::hash($token), 'report_token' => $token,
            'mode' => 'internal', 'status' => 'completed', 'categories' => $item->packages, 'scope' => [], 'rules_version' => '7.1.0', 'score_version' => 'not_implemented', 'public_preview_enabled' => false, 'completed_at' => now(), 'expires_at' => now()->addHours(48)]);
        $item->update(['audit_id' => $audit->id]);
        $originalAudit = $audit->getAttributes();
        $originalItem = $item->getAttributes();
        $originalSource = $this->source->getAttributes();
        app(ManualRegistry::class)->erase($this->source, [$item->request_id]);
        DB::table('manual_sources')->where('id', $this->source->id)->update($originalSource);
        DB::table('manual_requests')->insert($originalItem);
        DB::table('audits')->where('id', $audit->id)->update($originalAudit);
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        $this->get('/admin/reports/'.$audit->id)->assertServiceUnavailable();
        $this->get('/report/'.$token)->assertServiceUnavailable();
        $this->assertSame('completed', $audit->fresh()->status);
        $this->assertSame('example.com', $audit->fresh()->host);
        $this->assertFalse(app(ManualRegistry::class)->allowsAudit($audit->fresh()));
    }

    public function test_neoverene_vymazy_v_souboru_vyzaduji_vyslovny_souhlas_a_velikost_je_omezena(): void
    {
        $payload = $this->payload();
        $item = $this->import($payload);
        $payload['requests'] = [];
        $payload['erased'] = [$item->request_id];
        try {
            app(SignedTransfer::class)->import($this->source, $this->signed($payload), false);
            $this->fail('Výmaz bez potvrzení nebyl odmítnutý.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
            $this->assertDatabaseCount('manual_requests', 1);
        }
        $this->expectException(HttpException::class);
        app(SignedTransfer::class)->verify($this->source, str_repeat('x', 131073));
    }

    public function test_selhana_vazba_auditu_vrati_transakci_a_uvolni_vlastni_kvotu(): void
    {
        $item = $this->import($this->payload());
        config(['manual.live_enabled' => true, 'crawler.enabled' => true, 'audit_pipeline.enabled' => true]);
        app(\App\Modules\Manual\ManualApproval::class)->approve($item, $this->owner, 'own', 'Lokální schválení pouze pro rollback testovacího auditu.');
        DB::listen(static function (\Illuminate\Database\Events\QueryExecuted $event): void {
            if (str_starts_with($event->sql, 'update "manual_requests"')) {
                throw new \RuntimeException('fixture_write_failure');
            }
        });
        config(['queue.default' => 'redis', 'database.redis.options.prefix' => 'allimedia_manual_rollback_'.Str::uuid().'_']);
        \Illuminate\Support\Facades\Redis::purge();
        Queue::swap($this->queues);
        $this->assertSame(0, $this->queues->connection('redis')->size('audits'));
        try {
            app(ManualWorkflow::class)->start($item, $this->owner);
            $this->fail('Chyba zápisu nebyla potvrzená.');
        } catch (\RuntimeException $error) {
            $this->assertSame('fixture_write_failure', $error->getMessage());
        }
        $this->assertDatabaseCount('audits', 0);
        $this->assertNull($item->fresh()->audit_id);
        $this->assertSame(0, \Illuminate\Support\Facades\Redis::connection()->zcard(config('audit_pipeline.quota_prefix').'active'));
        $this->assertSame(0, $this->queues->connection('redis')->size('audits'));
    }

    public function test_schvaleni_scope_vyzaduje_doklad_a_zmena_limitu_nebo_expirace_brani_startu(): void
    {
        $item = $this->import($this->payload());
        config(['manual.live_enabled' => true, 'crawler.enabled' => true, 'audit_pipeline.enabled' => true]);
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        $url = '/admin/manual/requests/'.$item->id;
        $this->postJson($url.'/approve', ['authority_kind' => 'own', 'confirm_scope' => true])->assertUnprocessable();
        $this->post($url.'/approve', ['authority_kind' => 'consent', 'authority_evidence' => 'Písemné oprávnění vlastníka uložené v klientském spisu.', 'confirm_scope' => true])->assertRedirect();
        Queue::assertNothingPushed();
        $this->assertStringNotContainsString('Písemné', DB::table('manual_requests')->where('id', $item->id)->value('approval'));
        config(['audit_pipeline.max_pages' => 6]);
        $this->postJson($url.'/start', ['confirm_authority' => true, 'confirm_scope' => true])->assertStatus(409);
        config(['audit_pipeline.max_pages' => 5]);
        $item->update(['approved_at' => now()->subMinutes(31)]);
        $this->postJson($url.'/start', ['confirm_authority' => true, 'confirm_scope' => true])->assertStatus(409);
        $this->assertDatabaseCount('audits', 0);
    }

    public function test_prazdny_nevysvetleny_report_nelze_schvalit_a_zmena_shrnuti_zneplatni_pdf(): void
    {
        $item = $this->import($this->payload());
        $token = ReportToken::generate();
        $audit = Audit::create(['user_id' => $this->owner->id, 'host' => $item->domain, 'normalized_url' => 'https://example.com/', 'public_token_hash' => ReportToken::hash($token), 'report_token' => $token,
            'mode' => 'internal', 'status' => 'completed', 'categories' => $item->packages, 'scope' => [], 'rules_version' => '7.1.0', 'score_version' => 'not_implemented', 'public_preview_enabled' => false, 'completed_at' => now(), 'expires_at' => now()->addHours(48)]);
        $item->update(['audit_id' => $audit->id]);
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        $this->postJson('/admin/manual/requests/'.$item->id.'/review', ['confirm_review' => true])->assertUnprocessable();
        app(ManualWorkflow::class)->review($item, $this->owner, 'Původní shrnutí.', 'Nejsou dostupné síťové podklady, všechny výsledky zůstávají neověřené.');
        $hash = app(\App\Modules\Reports\Pdf\PdfTasks::class)->selectionHash($audit, $audit->categories);
        $item->update(['client_summary' => 'Změněné shrnutí.']);
        $this->assertNotSame($hash, app(\App\Modules\Reports\Pdf\PdfTasks::class)->selectionHash($audit, $audit->categories));
        $this->postJson('/admin/manual/requests/'.$item->id.'/manifest', [])->assertStatus(409);
        $item->update(['client_summary' => '<script>bez vykonání</script>']);
        $html = app(\App\Modules\Reports\Pdf\PdfDocument::class)->html($audit->fresh(), $audit->categories);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>bez vykonání', $html);
    }

    public function test_odmitnuti_nejasneho_opravneni_nespusti_job_a_zrusi_schvaleni(): void
    {
        $item = $this->import($this->payload());
        app(\App\Modules\Manual\ManualApproval::class)->approve($item, $this->owner, 'own', 'Pouze testovací doklad pro místní fixture.');
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner));
        $this->post('/admin/manual/requests/'.$item->id.'/reject', ['reason' => 'Není doložené oprávnění k požadovanému rozsahu.'])->assertRedirect();
        $this->assertNull($item->fresh()->approved_at);
        $this->assertSame('rejected', $item->fresh()->approval['kind']);
        $this->assertDatabaseCount('audits', 0);
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('manual_events', ['manual_request_id' => $item->id, 'state' => 'rejected']);
    }
}
