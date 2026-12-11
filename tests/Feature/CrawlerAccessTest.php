<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Crawling\Contracts\PageFetcher;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\FetchResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CrawlerAccessTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $owner = User::factory()->create([
            'role' => 'owner', 'two_factor_secret' => encrypt('test'), 'two_factor_confirmed_at' => now(),
        ]);
        $this->actingAs($owner)->withSession($this->mfaSession($owner));
        return $owner;
    }

    public function test_verejne_api_nefunguje_ani_se_zapnutym_internim_crawlerem(): void
    {
        config(['crawler.enabled' => true, 'audit.public_enabled' => true]);
        $fetcher = $this->createMock(PageFetcher::class);
        $fetcher->expects($this->never())->method('fetch');
        $this->app->instance(PageFetcher::class, $fetcher);
        $this->postJson('/audits', ['url' => 'https://example.test', 'categories' => ['seo']])->assertStatus(503);
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertUnauthorized();
    }

    public function test_role_mfa_a_feature_flag_se_nedaji_obejit(): void
    {
        $fetcher = $this->createMock(PageFetcher::class);
        $fetcher->expects($this->never())->method('fetch');
        $this->app->instance(PageFetcher::class, $fetcher);
        $this->actingAs(User::factory()->create())->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertForbidden();
        $this->owner();
        $this->withSession(['admin.mfa_verified' => false])->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertRedirect('/admin/security');
        $this->withSession(['admin.mfa_verified' => true])->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertStatus(503);
        $this->assertDatabaseCount('crawl_fetches', 0);
    }

    public function test_autorizovany_vlastnik_ma_vyjimku_domeny_ale_html_se_neuklada(): void
    {
        config(['crawler.enabled' => true]);
        $this->owner();
        $fetcher = $this->createMock(PageFetcher::class);
        $fetcher->expects($this->once())->method('fetch')->with($this->callback(fn ($url): bool => $url->host === 'allimedia.cz'), true)
            ->willReturn(new FetchResult('https://allimedia.cz/?secret=x', 'https://allimedia.cz/', 200, contentType: 'text/html', html: 'TAJNY_HTML_OBSAH'));
        $this->app->instance(PageFetcher::class, $fetcher);
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://ALLIMEDIA.CZ./?secret=x'])->assertOk()
            ->assertJsonPath('status', 'completed')->assertDontSee('TAJNY_HTML_OBSAH')->assertDontSee('secret=x');
        $row = DB::table('crawl_fetches')->first();
        $this->assertSame('completed', $row->status);
        $this->assertStringNotContainsString('TAJNY_HTML_OBSAH', json_encode($row));
        $this->assertStringNotContainsString('allimedia.cz', json_encode($row));
    }

    public function test_duplicitni_domena_a_globalni_soubeznost_jsou_omezene(): void
    {
        config(['crawler.enabled' => true]);
        $this->owner();
        $key = hash_hmac('sha256', 'example.test', config('app.key'));
        $lock = Cache::lock('crawler:domain:'.$key, 60);
        $lock->get();
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertStatus(409);
        $lock->release();
        $lock = Cache::lock('crawler:global', 60);
        $lock->get();
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertStatus(429);
        $lock->release();
        $this->assertDatabaseCount('crawl_fetches', 0);
    }

    public function test_kvoty_ip_a_domeny_a_uvolneni_zamku_po_chybe(): void
    {
        config(['crawler.enabled' => true, 'crawler.requests_per_ip_minute' => 2, 'crawler.audits_per_domain_hour' => 1]);
        $this->owner();
        $fetcher = $this->createMock(PageFetcher::class);
        $fetcher->expects($this->exactly(2))->method('fetch')->willThrowException(new CrawlFailure('worker_unavailable'));
        $this->app->instance(PageFetcher::class, $fetcher);
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertStatus(422)->assertJsonPath('error_code', 'worker_unavailable');
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://example.test'])->assertStatus(429);
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://other.test'])->assertStatus(422);
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://third.test'])->assertStatus(429);
        $this->assertDatabaseCount('crawl_fetches', 2);
        $this->assertDatabaseHas('crawl_fetches', ['status' => 'failed', 'error_code' => 'worker_unavailable']);
    }

    public function test_retence_odstrani_stara_metadata_a_uzavre_prerusenou_ulohu(): void
    {
        $owner = $this->owner();
        $base = ['user_id' => $owner->id, 'host_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()];
        foreach ([['old', 'completed', now()->subDays(31), now()->subDays(31)], ['running', 'running', now()->subMinutes(11), null], ['fresh', 'completed', now(), now()]] as [$id, $status, $started, $finished]) {
            DB::table('crawl_fetches')->insert([...$base, 'id' => (string) \Illuminate\Support\Str::uuid(), 'error_code' => $id, 'status' => $status, 'started_at' => $started, 'finished_at' => $finished]);
        }
        $this->artisan('app:prune-crawler')->assertSuccessful();
        $this->assertDatabaseCount('crawl_fetches', 2);
        $this->assertDatabaseMissing('crawl_fetches', ['error_code' => 'old']);
        $this->assertDatabaseHas('crawl_fetches', ['error_code' => 'interrupted', 'status' => 'failed']);
        $this->assertDatabaseHas('crawl_fetches', ['error_code' => 'fresh', 'status' => 'completed']);
    }
}
