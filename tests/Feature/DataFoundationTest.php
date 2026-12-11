<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\Audit;
use App\Modules\Leads\Lead;
use App\Modules\Reports\ReportToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DataFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sifrovany_lead_soukromy_token_a_nullable_skore(): void
    {
        $token = ReportToken::generate();
        $audit = Audit::create([
            'public_token_hash' => ReportToken::hash($token),
            'host' => 'example.test', 'normalized_url' => 'https://example.test/',
            'categories' => ['technical', 'seo'], 'scope' => ['max_pages' => 25],
            'rules_version' => '1', 'score_version' => '1', 'expires_at' => now()->addHours(48),
        ]);
        $lead = Lead::create([
            'audit_id' => $audit->id, 'email' => 'kontakt@example.test',
            'email_hash' => hash_hmac('sha256', 'kontakt@example.test', config('app.key')),
            'retention_until' => now()->addDays(14),
        ]);
        $this->assertSame('kontakt@example.test', $lead->fresh()->email);
        $this->assertNotSame('kontakt@example.test', DB::table('leads')->value('email'));
        $this->assertArrayNotHasKey('email', $lead->toArray());
        $this->assertFalse($lead->fresh()->marketing_consent);
        $this->assertNull($lead->verified_at);
        $this->assertArrayNotHasKey('public_token_hash', $audit->toArray());
        DB::table('audit_scores')->insert([
            'audit_id' => $audit->id, 'category' => 'technical', 'score_version' => '1',
        ]);
        $this->assertNull(DB::table('audit_scores')->value('value'));
        $audit->delete();
        $this->assertDatabaseCount('leads', 1);
        $this->assertNull(Lead::firstOrFail()->audit_id);
        $this->assertDatabaseCount('audit_scores', 0);
    }

    public function test_databazove_testy_pouzivaji_oddelenou_databazi(): void
    {
        $name = DB::selectOne('select current_database() as name')->name;
        $this->assertSame('allimedia_audit_test', $name);
    }

    public function test_interaktivni_vytvoreni_vlastnika_bez_prednastaveneho_hesla(): void
    {
        $this->artisan('app:create-owner')
            ->expectsQuestion('Jméno vlastníka', 'Správce')
            ->expectsQuestion('E-mail vlastníka', 'spravce@example.test')
            ->expectsQuestion('Heslo (alespoň 16 znaků)', 'testovaci-heslo-123456')
            ->expectsQuestion('Zopakujte heslo', 'testovaci-heslo-123456')
            ->assertSuccessful();
        $this->assertDatabaseHas('users', ['email' => 'spravce@example.test', 'role' => 'owner']);
    }
}
