<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Integrations\Leads\ErasureLedger;
use App\Modules\Integrations\Leads\IntegrationIdentity;
use App\Modules\Integrations\Leads\LeadJournal;
use App\Modules\Leads\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LeadRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private IntegrationIdentity $identity;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = storage_path('app/private/phase10-'.Str::uuid().'.json');
        config(['leads_integration.enabled' => true, 'leads_integration.legal_approved' => true,
            'leads_integration.ledger_required' => true, 'leads_integration.ledger_path' => $this->path]);
        app(ErasureLedger::class)->initialize();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->identity = IntegrationIdentity::create(['user_id' => $owner->id, 'name' => 'Obnova fixture',
            'secret' => bin2hex(random_bytes(32)), 'expires_at' => now()->addHour()]);
    }

    protected function tearDown(): void
    {
        if (isset($this->path) && is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    private function lead(): Lead
    {
        return Lead::create(['email' => 'recovery@example.test', 'email_hash' => hash('sha256', (string) Str::uuid()),
            'domain' => 'example.test', 'categories' => ['seo'], 'verified_at' => now(), 'marketing_consent' => true,
            'consent_version' => 'fixture', 'consented_at' => now()->subMinute(), 'retention_until' => now()->addDays(30)]);
    }

    private function snapshot(string $query = ''): \Illuminate\Testing\TestResponse
    {
        $uri = '/api/integrations/leads/v1/snapshot'.$query;
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $canonical = implode("\n", ['GET', $uri, $time, $nonce, hash('sha256', '[]')]);
        return $this->getJson('https://localhost'.$uri, ['X-Allimedia-Identity' => $this->identity->id,
            'X-Allimedia-Time' => $time, 'X-Allimedia-Nonce' => $nonce,
            'X-Allimedia-Signature' => hash_hmac('sha256', $canonical, $this->identity->secret)]);
    }

    public function test_uplny_snapshot_ma_stabilni_manifest_a_odmita_zmenu_behem_strankovani(): void
    {
        config(['leads_integration.page_size' => 1]);
        $this->lead();
        $this->lead();
        $first = $this->snapshot()->assertOk()->assertJsonPath('total', 2)->assertJsonPath('has_more', true)->json();
        $query = '?after='.$first['after'].'&generation='.$first['generation'].'&revision='.$first['cursor'];
        $second = $this->snapshot($query)->assertOk()->assertJsonPath('has_more', false)->json();
        $this->assertSame($first['digest'], $second['digest']);
        $events = array_merge($first['events'], $second['events']);
        $this->assertSame(hash('sha256', implode("\n", array_map(fn (array $event): string => $event['id'].':'.$event['revision'], $events))), $first['digest']);
        $this->lead();
        $this->snapshot($query)->assertStatus(409);
        $this->snapshot('?after='.$first['after'])->assertUnprocessable();
    }

    public function test_registr_odmitne_obnovu_stare_sql_i_stareho_registru(): void
    {
        $this->lead();
        $old = file_get_contents($this->path);
        $this->snapshot()->assertOk();
        $current = file_get_contents($this->path);
        file_put_contents($this->path, $old);
        $this->snapshot()->assertServiceUnavailable();
        file_put_contents($this->path, $current);
        DB::table('lead_sync_state')->where('id', 1)->update(['revision' => 0]);
        $this->snapshot()->assertServiceUnavailable();
    }

    public function test_obnova_neozivi_vymazane_osobni_udaje_a_revokuje_stare_klice(): void
    {
        $lead = $this->lead();
        $backup = $lead->getRawOriginal();
        $oldState = (array) DB::table('lead_sync_state')->where('id', 1)->first();
        $this->snapshot()->assertOk();
        app(LeadJournal::class)->forget([$lead->id]);
        $lead->delete();
        DB::table('leads')->insert($backup);
        DB::table('lead_sync_state')->where('id', 1)->update($oldState);
        $this->snapshot()->assertServiceUnavailable();
        config(['leads_integration.enabled' => false]);
        $this->assertSame(0, Artisan::call('app:leads-recover', ['--confirm' => true]));
        $this->assertNull(Lead::find($lead->id));
        $this->assertNotNull($this->identity->fresh()->revoked_at);
        $this->assertNotSame($oldState['generation'], DB::table('lead_sync_state')->value('generation'));
    }

    public function test_odvolany_souhlas_se_neobnovi_pouhou_obnovou_stareho_flagu(): void
    {
        $lead = $this->lead();
        $this->snapshot()->assertOk();
        $lead->update(['marketing_consent' => false]);
        $this->snapshot()->assertOk()->assertJsonPath('total', 0);
        $lead->update(['marketing_consent' => true]);
        $this->snapshot()->assertOk()->assertJsonPath('total', 0);
        $this->travel(2)->seconds();
        $lead->refresh()->update(['marketing_consent' => true, 'consented_at' => now()]);
        $this->snapshot()->assertOk()->assertJsonPath('total', 1);
    }

    public function test_chybejici_nebo_poskozeny_registr_nelze_tise_inicializovat(): void
    {
        unlink($this->path);
        $this->snapshot()->assertServerError();
        try {
            app(ErasureLedger::class)->initialize();
            $this->fail('Chybějící svázaný registr se nesmí vytvořit znovu.');
        } catch (\RuntimeException $error) {
            $this->assertSame('privacy_ledger_missing', $error->getMessage());
        }
        file_put_contents($this->path, '{"payload":"{}","mac":"invalid"}');
        $this->snapshot()->assertServerError();
    }

    public function test_obnovu_lze_provest_jen_pri_vypnutem_api_a_s_potvrzenim(): void
    {
        $this->assertSame(1, Artisan::call('app:leads-recover', ['--confirm' => true]));
        config(['leads_integration.enabled' => false]);
        $this->assertSame(1, Artisan::call('app:leads-recover'));
    }

    public function test_cteci_pojistka_neprovadi_automaticky_vymaz_pri_http_pozadavku(): void
    {
        $lead = $this->lead();
        $this->snapshot()->assertOk();
        $ledger = app(ErasureLedger::class);
        $this->assertTrue($ledger->allowsAccess());
        $ledger->record([['id' => $lead->id, 'hash' => $lead->email_hash, 'action' => 'delete']]);
        $this->assertFalse($ledger->allowsAccess());
        $this->get('/report/'.str_repeat('a', 64))->assertServiceUnavailable();
        $this->assertNotNull($lead->fresh());
        $this->snapshot()->assertOk();
        $this->assertNull($lead->fresh());
        $this->assertTrue($ledger->allowsAccess());
    }
}
