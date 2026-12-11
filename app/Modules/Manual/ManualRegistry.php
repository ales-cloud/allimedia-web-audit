<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use App\Modules\Audit\Audit;
use App\Modules\Reports\ReportRetention;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Oddělený write-ahead registr ručních přenosů bez kontaktních údajů. */
final class ManualRegistry
{
    public function fresh(ManualSource $source): bool
    {
        try {
            return ($this->read()[$source->id]['guard'] ?? null) === $source->guard;
        } catch (\Throwable) {
            return false;
        }
    }

    public function allowsAudit(Audit $audit): bool
    {
        $item = ManualRequest::where('audit_id', $audit->id)->first();
        if ($item === null) {
            return true;
        }
        $source = ManualSource::find($item->source_id);
        return $source !== null && $item->retention_until->isFuture() && $this->fresh($source);
    }

    public function pair(ManualSource $source): void
    {
        $this->file(static function (array &$data) use ($source): void {
            abort_if(isset($data[$source->id]), 409, 'Zdroj je již spárovaný.');
            $data[$source->id] = ['guard' => $source->guard, 'deleted' => []];
        }, true);
    }

    /** @param list<string> $ids */
    public function erase(ManualSource $source, array $ids): void
    {
        abort_unless($this->fresh($source), 503, 'Registr výmazů vyžaduje obnovu.');
        $auditIds = ManualRequest::where('source_id', $source->id)->whereIn('request_id', $ids)->pluck('audit_id', 'request_id')->all();
        $this->file(static function (array &$data) use ($source, $ids, $auditIds): void {
            foreach ($ids as $id) {
                $data[$source->id]['deleted'][$id] ??= ['until' => now()->addDays(30)->toIso8601String(), 'audit_id' => $auditIds[$id] ?? null];
            }
            if ($ids !== []) {
                $data[$source->id]['guard'] = (string) Str::uuid();
            }
        });
        $this->reconcile($source);
    }

    public function recover(ManualSource $source, string $backupCreated): void
    {
        $timestamp = strtotime($backupCreated);
        abort_unless($timestamp !== false && $timestamp <= time() && $timestamp >= time() - 7 * 86400, 422, 'Obnovit lze pouze SQL zálohu nejvýše sedm dní starou.');
        $this->reconcile($source);
    }

    /** @return array<string, array{guard: string, deleted: array<string, array{until: string, audit_id: ?string}>}> */
    public function read(): array
    {
        return $this->file(static fn (array &$data): array => $data);
    }

    public function prune(): void
    {
        foreach (ManualSource::all() as $source) {
            if (!$this->fresh($source)) {
                continue;
            }
            $this->erase($source, ManualRequest::where('source_id', $source->id)->where('retention_until', '<=', now())->limit(100)->pluck('request_id')->all());
        }
        if (!ManualSource::exists()) {
            return;
        }
        $this->file(static function (array &$data): void {
            foreach ($data as &$source) {
                foreach ($source['deleted'] as $id => $record) {
                    if (strtotime($record['until']) <= time()) {
                        unset($source['deleted'][$id]);
                    }
                }
            }
        });
    }

    private function reconcile(ManualSource $source): void
    {
        $entry = $this->read()[$source->id] ?? null;
        abort_unless($entry !== null, 503, 'Nezávislý registr zdroje chybí.');
        DB::transaction(function () use ($source, $entry): void {
            $source = ManualSource::whereKey($source->id)->lockForUpdate()->firstOrFail();
            foreach ($entry['deleted'] as $id => $record) {
                if ($record['audit_id'] !== null && ($audit = Audit::find($record['audit_id'])) !== null) {
                    $audit->update(['expires_at' => now()->subSecond()]);
                    app(ReportRetention::class)->expire($audit);
                }
                ManualRequest::where('source_id', $source->id)->where('request_id', $id)->delete();
            }
            abort_unless(($this->read()[$source->id]['guard'] ?? null) === $entry['guard'], 409, 'Souběžný výmaz; opakujte operaci.');
            $source->update(['guard' => $entry['guard']]);
        });
    }

    /** @param callable(array<string, mixed>&): mixed $callback */
    private function file(callable $callback, bool $initialize = false): mixed
    {
        $path = (string) config('manual.registry_path');
        abort_if(is_link($path) || is_link(dirname($path)) || str_starts_with($path, public_path().'/'), 503);
        if (!is_file($path)) {
            abort_unless($initialize && !ManualSource::exists(), 503, 'Nezávislý registr chybí.');
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
        }
        $handle = fopen($path, $initialize ? 'c+b' : 'r+b');
        abort_unless($handle !== false && flock($handle, LOCK_EX), 503);
        try {
            chmod($path, 0600);
            $bytes = stream_get_contents($handle, 262145);
            abort_unless(is_string($bytes) && strlen($bytes) <= 262144 && ($bytes !== '' || $initialize), 503);
            $data = [];
            if ($bytes !== '') {
                $envelope = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
                abort_unless(is_string($envelope['payload'] ?? null) && is_string($envelope['mac'] ?? null) && hash_equals(hash_hmac('sha256', $envelope['payload'], (string) config('app.key')), $envelope['mac']), 503);
                $data = json_decode($envelope['payload'], true, 10, JSON_THROW_ON_ERROR);
                abort_unless(is_array($data), 503);
            }
            $before = $data;
            $result = $callback($data);
            if ($data !== $before) {
                $payload = json_encode($data, JSON_THROW_ON_ERROR);
                $json = json_encode(['payload' => $payload, 'mac' => hash_hmac('sha256', $payload, (string) config('app.key'))], JSON_THROW_ON_ERROR);
                abort_unless(strlen($json) <= 262144 && rewind($handle) && fwrite($handle, $json) === strlen($json) && ftruncate($handle, strlen($json)) && fflush($handle) && fsync($handle), 503);
            }
            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
