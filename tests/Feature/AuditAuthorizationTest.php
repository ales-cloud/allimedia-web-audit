<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Leads\EmailIdentity;
use App\Modules\Leads\Lead;
use App\Modules\Reports\Pdf\PdfReport;
use App\Modules\Reports\ReportToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AuditAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt(Str::random(32)), 'two_factor_confirmed_at' => now()]);
    }

    private function audit(?User $owner, bool $public = false): Audit
    {
        $token = ReportToken::generate();

        return Audit::create([
            'user_id' => $owner?->id, 'host' => 'example.test', 'normalized_url' => 'https://example.test/',
            'public_token_hash' => ReportToken::hash($token), 'report_token' => $token, 'mode' => $owner === null ? 'fixture' : 'internal',
            'public_preview_enabled' => $public, 'status' => 'completed', 'categories' => ['technical'], 'scope' => ['max_pages' => 2, 'max_depth' => 1, 'hostname' => 'example.test'],
            'rules_version' => '7.2.0', 'score_version' => 'not_implemented', 'completed_at' => now(), 'expires_at' => now()->addDay(),
        ]);
    }

    public function test_cizi_vlastnik_nema_pristup_k_internim_vysledkum_ani_s_podepsanou_adresou(): void
    {
        $this->withoutVite();
        Queue::fake();
        $owner = $this->owner();
        $other = $this->owner();
        $audit = $this->audit($owner);
        $pdf = PdfReport::create([
            'audit_id' => $audit->id, 'status' => 'completed', 'packages' => ['technical'],
            'selection_hash' => hash('sha256', 'fixture'), 'deadline_at' => now()->addDay(),
        ]);
        $download = URL::temporarySignedRoute('admin.pdf.download', now()->addMinutes(2), ['audit' => $audit, 'pdf' => $pdf]);
        $report = route('report.show', $audit->report_token);
        $status = route('report.status', $audit->report_token);
        $html = route('admin.reports.show', $audit);
        $this->get($html)->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get($html)->assertForbidden();
        $this->actingAs($owner)->get($html)->assertRedirect('/admin/security');
        $this->withSession($this->mfaSession($other))->get($html)->assertRedirect('/admin/security');
        $this->withSession($this->mfaSession($owner))->get($html)->assertOk();
        $this->getJson($status)->assertOk()->assertJsonPath('status', 'completed');
        $this->get($report)->assertOk();

        $this->actingAs($other)->withSession($this->mfaSession($other));
        foreach ([
            $html, $report, $status, $download,
            route('admin.pdf.show', $audit), route('admin.reports.review', $audit), route('admin.ai.export', $audit),
            route('admin.browser.asset', ['audit' => $audit, 'asset' => Str::uuid()]),
        ] as $path) {
            $this->get($path)->assertNotFound()->assertDontSee($audit->report_token);
        }
        foreach ([
            route('admin.pdf.store', $audit), route('admin.reports.review.store', $audit), route('admin.ai.export.prepare', $audit),
            route('admin.audits.cancel', $audit), route('report.lock', $audit->report_token), route('report.email', $audit->report_token),
        ] as $path) {
            $this->postJson($path)->assertNotFound();
        }
        Queue::assertNothingPushed();
        $this->assertSame('completed', $audit->fresh()->status);
        $this->assertDatabaseCount('report_reviews', 0);
    }

    public function test_verejny_nahled_nepridava_cizimu_vlastnikovi_soukroma_prava(): void
    {
        $this->withoutVite();
        $other = $this->owner();
        $audit = $this->audit($this->owner(), public: true);
        $this->actingAs($other)->withSession($this->mfaSession($other));
        $this->get(route('report.show', $audit->report_token))->assertOk()->assertViewIs('reports.preview');
        $this->get(route('admin.reports.show', $audit))->assertNotFound();
        $this->get(route('admin.ai.export', $audit))->assertNotFound();
        $this->postJson(route('admin.ai.export.prepare', $audit))->assertNotFound();

        $fixture = $this->audit(null, public: true);
        $this->get(route('admin.reports.show', $fixture))->assertOk();
        $this->get(route('admin.ai.export', $fixture))->assertOk();
        $this->get(route('admin.pdf.show', $fixture))->assertNotFound();
    }

    public function test_evidence_kontaktu_respektuje_prirazene_vlastniky_a_sdilenou_ukazku(): void
    {
        $this->withoutVite();
        $first = $this->owner();
        $second = $this->owner();
        foreach ([
            ['prvni@example.test', $this->audit($first)],
            ['druhy@example.test', $this->audit($second, public: true)],
            ['ukazka@example.test', $this->audit(null, public: true)],
            ['neprirazeny@example.test', null],
        ] as [$email, $audit]) {
            Lead::create([
                'audit_id' => $audit?->id, 'email' => $email, 'email_hash' => EmailIdentity::hash($email),
                'domain' => 'example.test', 'categories' => ['technical'], 'report_status' => 'completed', 'retention_until' => now()->addDay(),
            ]);
        }
        $this->actingAs($first)->withSession($this->mfaSession($first))->get('/admin/leads')->assertOk()
            ->assertSee('prvni@example.test')->assertSee('ukazka@example.test')
            ->assertDontSee('druhy@example.test')->assertDontSee('neprirazeny@example.test');
        $this->get('/admin/leads?q=druhy@example.test')->assertOk()->assertSee('0 kontaktů');
        $this->actingAs($second)->withSession($this->mfaSession($second))->get('/admin/leads')->assertOk()
            ->assertSee('druhy@example.test')->assertSee('ukazka@example.test')->assertDontSee('prvni@example.test');
    }
}
