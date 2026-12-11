<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\URL;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

URL::forceRootUrl('http://nginx:8080');
$html = Blade::render(
    '<x-report-document title="Ověření brandingu"><h1 class="font-display text-2xl font-bold">Ověření brandingu</h1><p class="mt-4">Zkušební tisková šablona s originálním logem. Nejde o výsledek auditu.</p></x-report-document>',
);
if (file_put_contents(storage_path('app/private/branding-preview.html'), $html) === false) {
    throw new RuntimeException('Testovací dokument se nepodařilo uložit.');
}
echo "Vygenerovaná soukromá testovací šablona.\n";
