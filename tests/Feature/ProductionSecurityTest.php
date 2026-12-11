<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Admin\OperationsSignals;
use App\Modules\Security\ConfiguredProxies;
use App\Modules\Security\ProductionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ProductionSecurityTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    public function test_produkce_vyzaduje_https_spravny_host_a_bezpecnou_session(): void
    {
        config(['production.enforce' => true, 'app.url' => 'https://audit.example.test', 'app.debug' => false,
            'session.secure' => true, 'session.http_only' => true, 'session.encrypt' => true,
            'session.same_site' => 'strict', 'session.driver' => 'redis', 'cache.default' => 'redis',
            'queue.default' => 'redis', 'database.redis.default.password' => str_repeat('a', 64)]);
        $guard = new ProductionGuard();
        $this->assertSame(200, $guard->handle(Request::create('https://audit.example.test'), fn () => new Response())->getStatusCode());
        foreach (['http://audit.example.test', 'https://evil.example.test'] as $url) {
            try {
                $guard->handle(Request::create($url), fn () => new Response());
                $this->fail('Neplatný produkční požadavek se musí odmítnout.');
            } catch (HttpException $error) {
                $this->assertSame(503, $error->getStatusCode());
            }
        }
        config(['session.encrypt' => false]);
        $this->expectException(HttpException::class);
        $guard->handle(Request::create('https://audit.example.test'), fn () => new Response());
    }

    public function test_podvrzene_forwarded_hlavicky_nenahrazuji_duveryhodnou_proxy(): void
    {
        config(['production.trusted_proxies' => ['10.20.30.40']]);
        $request = Request::create('http://audit.example.test', server: ['REMOTE_ADDR' => '10.20.30.41',
            'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_HOST' => 'evil.example.test']);
        $middleware = new ConfiguredProxies();
        $middleware->handle($request, fn () => new Response());
        $this->assertFalse($request->isSecure());
        $request->server->set('REMOTE_ADDR', '10.20.30.40');
        $middleware->handle($request, fn () => new Response());
        $this->assertTrue($request->isSecure());
        $this->assertSame('audit.example.test', $request->getHost());
    }

    public function test_proxy_wildcard_se_odmitne(): void
    {
        config(['production.trusted_proxies' => ['*']]);
        $this->expectException(\RuntimeException::class);
        (new ConfiguredProxies())->handle(Request::create('http://localhost'), fn () => new Response());
    }

    public function test_telemetrie_uklada_pouze_agregovane_poctr_hodinovych_signalu(): void
    {
        $key = 'operations:'.gmdate('YmdH').':quota_rejections';
        $before = (int) Cache::store('redis')->get($key, 0);
        (new OperationsSignals())->terminate(Request::create('http://localhost/audits?token=secret'), new Response(status: 429));
        $this->assertSame($before + 1, (int) Cache::store('redis')->get($key));
        $this->assertSame([], config('cors.allowed_origins'));
    }
}
