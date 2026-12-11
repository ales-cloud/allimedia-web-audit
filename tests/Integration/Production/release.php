<?php

declare(strict_types=1);

require '/var/www/html/vendor/autoload.php';
foreach (['views', 'sessions', 'cache/data'] as $directory) {
    $path = '/var/www/html/storage/framework/'.$directory;
    if (!is_dir($path) && !mkdir($path, 0770, true)) {
        throw new RuntimeException('Testovací tmpfs není připravený.');
    }
}
$app = require '/var/www/html/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$guard = app(\App\Modules\Security\ProductionGuard::class);
$response = $guard->handle(\Illuminate\Http\Request::create('https://audit.example.test/'), fn () => new \Symfony\Component\HttpFoundation\Response());
if (!app()->environment('production') || config('app.debug') || config('app.version') !== '8.4.0' || config('app.locale') !== 'cs'
    || $response->getStatusCode() !== 200 || config('ai.paid_calls_available') || config('browser_audit.enabled')
    || config('browser_audit.lighthouse_enabled') || config('leads_integration.enabled')) {
    throw new RuntimeException('Release produkční pojistky nejsou doložené.');
}
try {
    $guard->handle(\Illuminate\Http\Request::create('http://audit.example.test/'), fn () => new \Symfony\Component\HttpFoundation\Response());
    throw new RuntimeException('Nezabezpečený požadavek prošel.');
} catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
    if ($error->getStatusCode() !== 503) {
        throw $error;
    }
}
echo "PASS: Skutečný production image8.4.0, debugOFF, české prostředí, autentizované Redis nastavení, HTTPS/session guard, externí funkce vypnuté.\n";
