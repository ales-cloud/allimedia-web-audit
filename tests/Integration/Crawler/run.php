<?php

declare(strict_types=1);

use App\Modules\Crawling\Runtime\UnixRpcClient;

require '/worker/vendor/autoload.php';
$count = 0;
$check = static function (bool $condition, string $name) use (&$count): void {
    if (!$condition) {
        throw new RuntimeException('Selhala integrační kontrola: '.$name);
    }
    $count++;
    echo 'OK '.$name."\n";
};
$client = new UnixRpcClient('/run/crawler/worker.sock', 15);
$browserPermits = 0;
try {
    $client->call(['operation' => 'browser_resource', 'url' => 'http://fixture.test/browser/style.css', 'kind' => 'browser_stylesheet', 'scope_host' => 'fixture.test', 'external_hosts' => []], static function () use (&$browserPermits): void {
        $browserPermits++;
    });
    $check(false, 'Vypnutý broker nesmí povolit HTTP');
} catch (\App\Modules\Crawling\CrawlFailure $exception) {
    $check($exception->reason === 'worker_failed' && $browserPermits === 0, 'Browser resource RPC bez explicitního povolení odmítnut před rezervací i HTTP');
}
$fetch = static fn (string $url, bool $owner = false): array => $client->call(['operation' => 'fetch', 'url' => $url, 'allow_protected' => $owner]);
foreach (['http://fixture.test/ok', 'https://fixture.test/ok', 'http://ipv6.fixture.test/ok'] as $url) {
    $result = $fetch($url);
    $check($result['errorCode'] === null && $result['httpStatus'] === 200, 'HTML, TLS/SNI a IPv6 '.$url);
    $check(str_contains(base64_decode($result['body_base64']), 'Zkušební stránka'), 'Skutečný obsah');
    $check(!isset($result['headers']['set-cookie']), 'Cookie se nepřenáší dál');
    $o = $result['observations'];
    $check($o['cookies'] === 1 && $o['cookie_secure_missing'] === 1 && !str_contains(json_encode($o), 'secret'), 'Pouze agregace cookies bez identifikátorů');
    $check($o['dns_ipv4'] + $o['dns_ipv6'] > 0 && $o['identity_requested'] === true, 'DNS metadata pocházejí ze schváleného spojení');
    if (str_starts_with($url, 'https:')) {
        $check($o['tls_verified'] === true && $o['tls_not_before'] <= time() && $o['tls_not_after'] > time(), 'Certifikát stejného ověřeného TLS spojení');
    }
}
foreach (['/redirect' => 1, '/chain/0' => 3] as $path => $hops) {
    $result = $fetch('http://fixture.test'.$path);
    $check($result['errorCode'] === null && count($result['redirects']) === $hops && $result['finalUrl'] === 'http://fixture.test/ok', 'Redirect chain '.$path);
}
$result = $fetch('http://fixture.test/upgrade');
$check($result['errorCode'] === null && $result['finalUrl'] === 'https://fixture.test/ok' && count($result['redirects']) === 1 && $result['observations']['tls_verified'] === true, 'HTTP na HTTPS a metadata finálního připnutého TLS spojení');
$result = $fetch('http://fixture.test/charset');
$check(str_contains(base64_decode($result['body_base64']), 'Žluťoučký kůň') && $result['charset'] === 'windows-1250', 'Charset a převod obsahu');
$result = $fetch('http://fixture.test/missing');
$check($result['errorCode'] === null && $result['httpStatus'] === 404, 'HTTP 404 není chyba transportu ani fiktivní skóre');
foreach ([
    'http://mixed.fixture.test/ok' => 'blocked_ip',
    'http://private.fixture.test/ok' => 'blocked_ip',
    'http://metadata.fixture.test/ok' => 'blocked_ip',
    'http://glue.fixture.test/ok' => 'blocked_ip',
    'http://mapped.fixture.test/ok' => 'blocked_ip',
    'http://ula.fixture.test/ok' => 'blocked_ip',
    'http://cname.fixture.test/ok' => 'blocked_ip',
    'http://fixture.test/private' => 'blocked_ip',
    'http://fixture.test/localhost' => 'blocked_url_or_domain',
    'http://fixture.test/metadata' => 'blocked_url_or_domain',
    'http://fixture.test/mapped' => 'blocked_url_or_domain',
    'http://fixture.test/port' => 'blocked_url_or_domain',
    'http://fixture.test/protected' => 'blocked_url_or_domain',
    'http://fixture.test/loop' => 'redirect_loop',
    'http://fixture.test/infinite/0' => 'redirect_limit',
    'http://fixture.test/slow' => 'timeout',
    'http://fixture.test/large' => 'response_too_large',
    'http://fixture.test/chunked-large' => 'response_too_large',
    'http://fixture.test/headers-large' => 'headers_too_large',
    'http://fixture.test/malformed' => 'invalid_headers',
    'http://fixture.test/folded' => 'invalid_headers',
    'http://fixture.test/duplicate' => 'invalid_headers',
    'http://fixture.test/gzip' => 'unsupported_encoding',
    'http://fixture.test/json' => 'unsupported_content_type',
    'http://unavailable.fixture.test/ok' => 'timeout',
    'https://fixture.test/downgrade' => 'https_downgrade',
    'https://other.test/ok' => 'tls_failed',
] as $url => $expected) {
    $result = $fetch($url);
    $check($result['errorCode'] === $expected && $result['body_base64'] === '', $expected.' '.$url.' skutečnost='.($result['errorCode'] ?? 'none'));
}
foreach (['http://allimedia.cz/ok', 'http://WWW.ALLIMEDIA.CZ./ok', 'http://fixture-protected.allimedia.cz/ok'] as $url) {
    $result = $fetch($url);
    $check($result['errorCode'] === 'blocked_url_or_domain', 'Veřejně chráněná doména');
}
$result = $fetch('http://allimedia.cz/ok', true);
$check($result['errorCode'] === null, 'Vlastnická výjimka pouze proti lokální DNS fixture');
$result = $fetch('http://private.fixture.test/ok', true);
$check($result['errorCode'] === 'blocked_ip', 'Vlastník nesmí obejít SSRF');
$result = $fetch('http://rebind.fixture.test/rebind');
$check($result['errorCode'] === 'blocked_ip' && count($result['redirects']) === 1, 'DNS rebinding po redirectu');

$image = static fn (string $path, ?Closure $permit = null): array => $client->call(['operation' => 'resource', 'url' => 'http://fixture.test'.$path, 'kind' => 'image', 'scope_host' => 'fixture.test', 'allow_protected' => true], $permit ?? static function (): void {
});
foreach (['/good-image.png' => 200, '/broken-image.png' => 404, '/head-large.png' => 200, '/head-unsupported.png' => 405] as $path => $status) {
    $result = $image($path);
    $check($result['errorCode'] === null && $result['httpStatus'] === $status && $result['body_base64'] === '', 'HEAD bez těla '.$path);
}
$reserved = 0;
$result = $image('/head-redirect.png', static function () use (&$reserved): void {
    $reserved++;
});
$check($result['errorCode'] === null && count($result['redirects']) === 1 && $reserved === 2, 'Každý HEAD redirect má rezervaci');
$check($image('/head-private.png')['errorCode'] === 'out_of_scope', 'HEAD nesmí přesměrovat mimo scope');
$check($image('/head-unsafe.png')['errorCode'] === 'unsafe_discovery_url', 'HEAD nesmí načíst akční cestu');
$result = $image('/good-image.png', static function (): void {
    throw new RuntimeException('Zamítnutá kvóta');
});
$check($result['errorCode'] === 'quota_denied', 'Zamítnutá HEAD kvóta blokuje HTTP');

// Kontrolní spojení bez firewallu dokládají, že testované cíle skutečně naslouchají.
foreach (['93.184.216.2', '172.30.85.2'] as $ip) {
    foreach ([80, 443, 5432, 6379] as $port) {
        $socket = @stream_socket_client('tcp://'.$ip.':'.$port, $errno, $message, 1);
        $check(is_resource($socket), 'Kontrolní otevřený port '.$ip.':'.$port);
        fclose($socket);
    }
}
for ($index = 0; $index < 65; $index++) {
    $result = $fetch('http://fixture.test/ok');
    if ($result['errorCode'] === 'server_rate_limit') {
        break;
    }
}
$check($result['errorCode'] === 'server_rate_limit', 'Limit požadavků na hostitele/cílový server');
echo 'Celkem '.$count." integračních kontrol prošlo.\n";
