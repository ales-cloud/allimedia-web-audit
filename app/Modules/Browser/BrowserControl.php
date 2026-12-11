<?php

declare(strict_types=1);

namespace App\Modules\Browser;

final class BrowserControl
{
    public function __construct(private ?string $socketPath = null)
    {
    }
    /** @return array<string, mixed> */
    public function request(string $operation, ?string $id = null, ?string $fence = null): array
    {
        if (!in_array($operation, ['health', 'cancel', 'test_crash'], true) || ($operation === 'test_crash' && !app()->environment('testing'))) {
            return ['ok' => false];
        }
        $socket = @stream_socket_client('unix://'.($this->socketPath ?? config('browser_audit.socket')), $errno, $error, 1);
        if ($socket === false) {
            return ['ok' => false];
        }
        try {
            stream_set_timeout($socket, 3);
            $payload = json_encode(['operation' => $operation, 'task_id' => $id, 'fence' => $fence], JSON_THROW_ON_ERROR)."\n";
            if (@fwrite($socket, $payload) !== strlen($payload)) {
                return ['ok' => false];
            }
            $line = fgets($socket, 2049);
            $data = $line === false ? null : json_decode($line, true, 8);
            return is_array($data) ? $data : ['ok' => false];
        } finally {
            fclose($socket);
        }
    }
}
