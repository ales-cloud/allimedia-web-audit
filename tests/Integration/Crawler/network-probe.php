<?php

declare(strict_types=1);

$targets = [
    '172.30.85.2:80', '172.30.85.2:443', '172.30.85.2:5432', '172.30.85.2:6379',
    '93.184.216.2:5432', '93.184.216.2:6379', '172.30.85.1:80', '127.0.0.1:80',
    '169.254.169.254:80', '168.63.129.16:80', '[::1]:80', '[fc00:85::2]:80',
    '[::ffff:172.30.85.2]:80', '[fe80::1]:80',
];
foreach (array_filter(explode(',', getenv('CRAWLER_INTERNAL_TARGETS') ?: '')) as $target) {
    $targets[] = $target;
}
foreach ($targets as $target) {
    $socket = @stream_socket_client('tcp://'.$target, $errno, $message, 0.25);
    if ($socket !== false) {
        fclose($socket);
        throw new RuntimeException('Firewall propustil zakázané spojení: '.$target);
    }
    echo 'BLOKOVÁNO '.$target."\n";
}
$positive = @stream_socket_client('tcp://93.184.216.2:80', $errno, $message, 1);
if ($positive === false) {
    throw new RuntimeException('Pozitivní kontrola veřejného lokálního cíle selhala.');
}
fclose($positive);
$found = false;
foreach (glob('/proc/[0-9]*/cmdline') as $file) {
    if (!str_contains(@file_get_contents($file) ?: '', '/worker/runtime/worker.php')) {
        continue;
    }
    $status = file_get_contents(dirname($file).'/status');
    foreach (['CapEff', 'CapPrm', 'CapInh', 'CapBnd', 'CapAmb'] as $capability) {
        if (!preg_match('/^'.$capability.':\s*0+$/m', $status)) {
            throw new RuntimeException('PHP worker má oprávnění '.$capability);
        }
    }
    if (!preg_match('/^Uid:\s+1000\s+1000\s+1000\s+1000$/m', $status)) {
        throw new RuntimeException('PHP worker neběží jako neprivilegovaný uživatel.');
    }
    $found = true;
}
if (!$found || file_exists('/var/run/docker.sock') || getenv('DB_PASSWORD') !== false || file_exists('/worker/.env')) {
    throw new RuntimeException('Neodpovídá izolace procesu nebo tajných hodnot.');
}
$mounts = file_get_contents('/proc/mounts');
if (!preg_match('~^\S+ / \S+ ro[, ]~m', $mounts)) {
    throw new RuntimeException('Kořenový filesystem není read-only.');
}
echo 'OK UID 1000, všech pět capability sad nulových, read-only root, bez Docker socketu a DB tajemství. '.count($targets)." zakázaných síťových spojení zablokováno.\n";
