<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
$body = '';
$curl = curl_init('https://publicsuffix.org/list/public_suffix_list.dat');
curl_setopt_array($curl, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
        if (strlen($body) + strlen($chunk) > 2097152) {
            return 0;
        }
        $body .= $chunk;
        return strlen($chunk);
    },
]);
if (!curl_exec($curl) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200
    || !str_contains($body, '// ===END ICANN DOMAINS===') || !str_contains($body, '// ===END PRIVATE DOMAINS===')) {
    throw new RuntimeException('Aktualizace PSL selhala, původní snapshot zůstává zachovaný.');
}
\Pdp\Rules::fromString($body);
$directory = __DIR__.'/../resources/data';
if (!is_dir($directory)) {
    mkdir($directory, 0755, true);
}
file_put_contents($directory.'/public_suffix_list.dat.tmp', $body, LOCK_EX);
rename($directory.'/public_suffix_list.dat.tmp', $directory.'/public_suffix_list.dat');
file_put_contents($directory.'/psl.json', json_encode(['downloaded_at' => gmdate(DATE_ATOM), 'sha256' => hash('sha256', $body), 'source' => 'https://publicsuffix.org/list/public_suffix_list.dat'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX);
echo "Úplný PSL snapshot ICANN/PRIVATE byl aktualizovaný.\n";
