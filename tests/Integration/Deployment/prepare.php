<?php

declare(strict_types=1);

$root = getenv('DEPLOY_TEST_WEB');
if (!$root || !str_starts_with($root, '/var/www/html/.artifacts/deploy-test-') || !is_dir($root.'/public')) {
    throw new RuntimeException('Není připraven izolovaný testovací adresář.');
}
foreach (['.env.production', 'private-secret.txt', 'public/.env', 'public/backup.sql', 'public/example.php.bak', 'public/example.php', 'public/access.log'] as $file) {
    file_put_contents($root.'/'.$file, 'DEPLOYMENT_TEST_SECRET');
}
mkdir($root.'/public/.secrets', 0700);
file_put_contents($root.'/public/.secrets/redis-password', 'DEPLOYMENT_TEST_SECRET');
symlink('/var/www/html/private-secret.txt', $root.'/public/leak.txt');
symlink('/var/www/html/config', $root.'/public/leak-directory');
