<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Runtime;

use App\Modules\Crawling\CrawlFailure;
use Closure;

final class UnixRpcClient
{
    public function __construct(private string $socket, private int $timeoutSeconds = 70)
    {
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function call(array $request, ?Closure $permit = null): array
    {
        $connection = @stream_socket_client('unix://'.$this->socket, $errno, $message, 2);
        if ($connection === false) {
            throw new CrawlFailure('worker_unavailable');
        }
        try {
            stream_set_timeout($connection, $this->timeoutSeconds);
            $payload = json_encode($request, JSON_THROW_ON_ERROR)."\n";
            if (strlen($payload) > 4096) {
                throw new CrawlFailure('invalid_request');
            }
            $written = 0;
            while ($written < strlen($payload)) {
                $count = @fwrite($connection, substr($payload, $written));
                if ($count === false || $count === 0) {
                    throw new CrawlFailure('worker_unavailable');
                }
                $written += $count;
            }
            $rounds = 0;
            do {
                $line = fgets($connection, 12582913);
                if ($line === false || !str_ends_with($line, "\n") || strlen($line) > 12582912) {
                    throw new CrawlFailure('invalid_worker_response');
                }
                $data = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['operation'] ?? '') === 'reserve') {
                    if (++$rounds > 33 || $permit === null) {
                        throw new CrawlFailure('invalid_worker_response');
                    }
                    try {
                        $permit($data);
                        $reply = ['allowed' => true];
                    } catch (\Throwable) {
                        $reply = ['allowed' => false];
                    }
                    if (@fwrite($connection, json_encode($reply, JSON_THROW_ON_ERROR)."\n") === false) {
                        throw new CrawlFailure('worker_unavailable');
                    }
                    continue;
                }
                break;
            } while (true);
            if (!is_array($data) || isset($data['error'])) {
                throw new CrawlFailure(in_array($data['error'] ?? '', ['crawler_disabled', 'invalid_request', 'job_timeout'], true) ? $data['error'] : 'worker_failed');
            }
            return $data;
        } finally {
            fclose($connection);
        }
    }
}
