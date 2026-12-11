<?php

declare(strict_types=1);

$checks = 0;
function check(bool $condition, string $name): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($name);
    }
    $checks++;
    echo 'OK '.$name."\n";
}
function get(string $path): array
{
    $context = stream_context_create(['http' => ['timeout' => 5,'ignore_errors' => true,'follow_location' => 0]]);
    $body = file_get_contents('http://nginx:8080'.$path, false, $context);
    $headers = $http_response_header;
    preg_match('/^HTTP\/[0-9.]+\s+(\d+)/', $headers[0] ?? '', $match);
    return [(int)($match[1] ?? 0),$body === false ? '' : $body];
}
try {
    require '/var/www/html/vendor/autoload.php';
    check(!Composer\InstalledVersions::isInstalled('phpunit/phpunit'), 'Pouze produkční Composer závislosti');
    $app = require '/var/www/html/bootstrap/app.php';
    check($app->publicPath() === '/var/www/html/public', 'Skutečná Laravel public path balíčku');
    $manifest = json_decode(file_get_contents('/var/www/html/public/build/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['resources/css/app.css','resources/css/pdf.css','resources/js/app.js'] as $entry) {
        check(isset($manifest[$entry]) && is_file('/var/www/html/public/build/'.$manifest[$entry]['file']), 'Vite manifest: '.$entry);
        [$status] = get('/build/'.$manifest[$entry]['file']);
        check($status === 200, 'Veřejný sestavený asset: '.$entry);
    }
    [$status,$home] = get('/');
    check($status === 200 && str_contains($home, 'Allimedia'), 'Aplikace funguje z upload kořene web (HTTP '.$status.')');
    foreach (['/.env','/.env.production','/config/app.php','/vendor/autoload.php','/artisan','/composer.json','/composer.lock','/storage/logs/laravel.log','/bootstrap/cache/packages.php','/backup.sql','/example.php.bak','/example.php','/access.log','/leak.txt','/leak-directory/app.php','/_private/.env','/%2eenv','/%2e%2e/.env.production','/%252e%252e/.env.production','/public/../.env.production','//.env'] as $path) {
        [$status,$body] = get($path);
        check(in_array($status, [400,403,404], true) && !str_contains($body, 'DEPLOYMENT_TEST_SECRET') && !str_contains($body, '<?php'), 'Skutečný Nginx chrání '.$path);
    }
    foreach (['/images/branding/logo-green_trans-bg-webp.webp','/images/branding/ico-green_transp-bg.webp','/favicon.ico','/site.webmanifest'] as $path) {
        [$status,$body] = get($path);
        check($status === 200 && strlen($body) > 30, 'Původní veřejný brandový asset: '.$path);
    }
    check((fileperms('/var/www/html/storage') & 0007) === 0, 'Privátní storage není zapisovatelná ani čitelná pro ostatní');
    check((fileperms('/var/www/html/bootstrap/cache') & 0007) === 0, 'Privátní bootstrap cache není přístupná ostatním');
    check(!is_file('/var/www/html/.env'), 'Lokální .env není v artefaktu');
    check(!is_dir('/var/www/html/tests') && !is_dir('/var/www/html/node_modules'), 'Bez projektových testů a Node závislostí');
    check(!is_dir('/var/www/html/resources/fixtures') && !is_dir('/var/www/html/database/factories') && !is_dir('/var/www/html/database/seeders'), 'Bez ukázkových dat a testovacích uživatelských továren');
    foreach (['/.secrets/redis-password', '/%2esecrets/redis-password'] as $path) {
        [$status, $body] = get($path);
        check(in_array($status, [400, 403, 404], true) && !str_contains($body, 'DEPLOYMENT_TEST_SECRET'), 'Skutečný Nginx chrání tajemství: '.$path);
    }
    echo 'Deployment integrační kontroly: '.$checks."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Deployment test selhal: '.$exception->getMessage()."\n");
    exit(1);
}
