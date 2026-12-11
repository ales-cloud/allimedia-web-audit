<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$appConfig = require $root.'/config/app.php';
$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isLink()) {
        throw new RuntimeException('Symlink v distribučním balíčku.');
    }
    if (!$file->isFile()) {
        continue;
    }
    $relative = substr($file->getPathname(), strlen($root) + 1);
    if ($relative === 'release-manifest.json') {
        continue;
    }
    if (preg_match('~(?:^|/)(?:\.env|\.secrets|node_modules|tests|test-results|playwright-report)(?:/|$)~', $relative)
        || (str_starts_with($relative, 'storage/') && !str_ends_with($relative, '/.gitignore'))) {
        throw new RuntimeException('Nepovolený obsah distribučního balíčku: '.$relative);
    }
    $files[$relative] = hash_file('sha256', $file->getPathname());
}
ksort($files);
file_put_contents($root.'/release-manifest.json', json_encode(['version' => $appConfig['version'], 'document_root' => 'web/public',
    'composer_lock_sha256' => hash_file('sha256', $root.'/composer.lock'), 'files' => $files], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
