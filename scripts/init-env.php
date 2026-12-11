<?php

declare(strict_types=1);

$root = dirname(__DIR__);

if (is_file($root.'/.env')) {
    fwrite(STDOUT, "Soubor .env již existuje, ponechán beze změny.\n");
    exit(0);
}

$example = file_get_contents($root.'/.env.example');
if ($example === false) {
    throw new RuntimeException('Nelze načíst .env.example.');
}
$environment = str_replace(
    ["APP_KEY=\n", "DB_PASSWORD=\n"],
    ['APP_KEY=base64:'.base64_encode(random_bytes(32))."\n", 'DB_PASSWORD='.bin2hex(random_bytes(32))."\n"],
    $example,
);
file_put_contents($root.'/.env', $environment);
chmod($root.'/.env', 0600);
fwrite(STDOUT, "Vytvořeno .env s náhodným klíčem a heslem databáze.\n");
