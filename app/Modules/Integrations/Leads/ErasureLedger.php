<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Leads;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Nezávislý write-ahead registr; běžná obnova SQL jej nesmí vrátit do minulosti. */
final class ErasureLedger
{
    public function required(): bool
    {
        return (bool) config('leads_integration.ledger_required');
    }

    /** Čtecí pojistka po obnově; neprovádí výmaz ani přepis souhlasů. */
    public function allowsAccess(): bool
    {
        if (!$this->required()) {
            return true;
        }
        try {
            $registry = $this->read();
            $state = DB::table('lead_sync_state')->where('id', 1)->first();
            if ($state->ledger_id !== $registry['id'] || (int) $state->revision !== $registry['head'] || $state->generation !== $registry['generation']) {
                return false;
            }
            return $state->ledger_guard === $registry['guard'];
        } catch (\Throwable) {
            return false;
        }
    }

    public function initialize(): void
    {
        $this->file(function (array &$data): void {
            if ($data === []) {
                $state = DB::table('lead_sync_state')->where('id', 1)->first();
                if ($state->ledger_id !== null) {
                    throw new RuntimeException('privacy_ledger_missing');
                }
                $data = ['id' => (string) Str::uuid(), 'guard' => (string) Str::uuid(), 'head' => (int) $state->revision, 'generation' => $state->generation, 'erased' => []];
                DB::table('lead_sync_state')->where('id', 1)->update(['ledger_id' => $data['id'], 'ledger_guard' => $data['guard']]);
            }
        }, true);
    }

    /** @return array{id: string, guard: string, head: int, generation: string, erased: array<string, array<string, mixed>>} */
    public function read(): array
    {
        return $this->file(static fn (array &$data): array => $data);
    }

    /** @param list<array{id: string, hash: ?string, action: string}> $records */
    public function record(array $records): void
    {
        if (!$this->required() || $records === []) {
            return;
        }
        $this->file(function (array &$data) use ($records): void {
            foreach ($records as $record) {
                if (!Str::isUuid($record['id']) || !in_array($record['action'], ['delete', 'revoke'], true)) {
                    throw new RuntimeException('privacy_ledger_invalid');
                }
                if (($data['erased'][$record['id']]['action'] ?? null) === 'delete') {
                    continue;
                }
                $data['erased'][$record['id']] = ['hash' => $record['hash'], 'action' => $record['action'], 'at' => now()->toIso8601String()];
                $data['guard'] = (string) Str::uuid();
            }
        });
    }

    public function checkpoint(int $revision, string $generation, ?string $expectedGuard = null): void
    {
        if ($this->required()) {
            $this->file(static function (array &$data) use ($revision, $generation, $expectedGuard): void {
                if ($expectedGuard !== null && $expectedGuard !== $data['guard']) {
                    throw new RuntimeException('privacy_ledger_changed');
                }
                $data['head'] = max($data['head'], $revision);
                $data['generation'] = $generation;
            });
        }
    }

    /** @param callable(array<string, mixed>&): mixed $operation */
    private function file(callable $operation, bool $initialize = false): mixed
    {
        $path = (string) config('leads_integration.ledger_path');
        $directory = dirname($path);
        if (is_link($path) || is_link($directory) || str_starts_with($path, public_path().'/')) {
            throw new RuntimeException('privacy_ledger_unsafe');
        }
        if ($initialize && !is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new RuntimeException('privacy_ledger_unavailable');
        }
        if (!$initialize && !is_file($path)) {
            throw new RuntimeException('privacy_ledger_missing');
        }
        $handle = fopen($path, $initialize ? 'c+b' : 'r+b');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('privacy_ledger_unavailable');
        }
        try {
            chmod($path, 0600);
            $bytes = stream_get_contents($handle, 4194305);
            if ($bytes === false || strlen($bytes) > 4194304 || ($bytes === '' && !$initialize)) {
                throw new RuntimeException('privacy_ledger_invalid');
            }
            $data = [];
            if ($bytes !== '') {
                $envelope = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR);
                if (!is_string($envelope['payload'] ?? null) || !is_string($envelope['mac'] ?? null)
                    || !hash_equals(hash_hmac('sha256', $envelope['payload'], (string) config('app.key')), $envelope['mac'])) {
                    throw new RuntimeException('privacy_ledger_invalid');
                }
                $data = json_decode($envelope['payload'], true, 8, JSON_THROW_ON_ERROR);
                if (!Str::isUuid($data['id'] ?? '') || !Str::isUuid($data['guard'] ?? '') || !is_int($data['head'] ?? null) || !Str::isUuid($data['generation'] ?? '') || !is_array($data['erased'] ?? null)) {
                    throw new RuntimeException('privacy_ledger_invalid');
                }
            }
            $before = $data;
            $result = $operation($data);
            if ($data !== $before) {
                $payload = json_encode($data, JSON_THROW_ON_ERROR);
                $encoded = json_encode(['payload' => $payload, 'mac' => hash_hmac('sha256', $payload, (string) config('app.key'))], JSON_THROW_ON_ERROR);
                if (strlen($encoded) > 4194304 || !rewind($handle) || fwrite($handle, $encoded) !== strlen($encoded)
                    || !ftruncate($handle, strlen($encoded)) || !fflush($handle) || !fsync($handle)) {
                    throw new RuntimeException('privacy_ledger_write_failed');
                }
            }
            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
