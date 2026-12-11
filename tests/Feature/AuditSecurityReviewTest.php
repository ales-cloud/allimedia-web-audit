<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\FetchLimits;
use App\Modules\Crawling\Network\ResponseHeaders;
use App\Modules\Security\UrlSafetyPolicy;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AuditSecurityReviewTest extends TestCase
{
    public function test_bezny_http_klient_neobejde_izolovany_transport(): void
    {
        $this->assertTrue(Http::preventingStrayRequests());
        $this->expectException(\Illuminate\Http\Client\StrayRequestException::class);
        Http::get('http://169.254.169.254/latest/meta-data/');
    }

    public function test_stejna_blokace_je_zaregistrovana_i_mimo_testovaci_prostredi(): void
    {
        $this->app->instance('env', 'local');
        Http::preventStrayRequests(false);
        (new \App\Providers\AppServiceProvider($this->app))->boot();
        $this->assertTrue(Http::preventingStrayRequests());
    }

    public function test_image_scope_nepovoli_svg_query_akci_ani_externi_host(): void
    {
        $policy = new UrlSafetyPolicy();
        $this->assertSame('https://example.com/photo.png', $policy->resolve('/photo.png', 'https://example.com/', 'example.com', 'image')->value);
        foreach (['/a.svg', '/a.png?token=secret', '/admin/a.png', '/delete.png', '//outside.example.org/a.png', '/a.php', '/a.jpg%252fdelete'] as $url) {
            try {
                $policy->resolve($url, 'https://example.com/', 'example.com', 'image');
                $this->fail('Nebezpečný obrazový cíl musí být odmítnut.');
            } catch (CrawlFailure) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_head_neprenasi_telo_ale_stale_omezuje_hlavicky(): void
    {
        $headers = new ResponseHeaders(new FetchLimits(maxBodyBytes: 1024), true);
        foreach (["HTTP/1.1 200 OK\r\n", "Content-Length: 9000000\r\n", "Content-Type: image/png\r\n", "\r\n"] as $line) {
            $headers->accept($line);
        }
        $this->assertSame(200, $headers->status);
        $this->expectException(CrawlFailure::class);
        $headers->accept("X-After: invalid\r\n");
    }

    public function test_sitove_primitivy_nejsou_v_controllerech_pravidlech_ani_orchestraci(): void
    {
        foreach (['app/Modules/Checks', 'app/Modules/Audit', 'app/Modules/Reports', 'app/Modules/Admin', 'app/Modules/Integrations/AI'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory))) as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                    if (is_array($token) && $token[0] === T_STRING) {
                        $this->assertNotContains(strtolower($token[1]), ['curl_init', 'curl_exec', 'fsockopen', 'stream_socket_client', 'dns_get_record', 'file_get_contents', 'fopen'], $file->getFilename());
                    }
                }
            }
        }
    }
}
