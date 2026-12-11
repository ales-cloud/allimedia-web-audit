<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property list<string> $packages
 * @property \Carbon\CarbonImmutable $submitted_at
 * @property \Carbon\CarbonImmutable $verified_at
 * @property \Carbon\CarbonImmutable $retention_until
 * @property \Carbon\CarbonImmutable|null $reviewed_at
 * @property \Carbon\CarbonImmutable|null $approved_at
 * @property array<string, mixed>|null $approval
 */
final class ManualRequest extends Model
{
    use HasUuids;
    protected $guarded = ['id'];
    protected $hidden = ['client_summary', 'approval', 'limitations_note'];

    protected function casts(): array
    {
        return ['packages' => 'array', 'client_summary' => 'encrypted', 'approval' => 'encrypted:array', 'approved_at' => 'immutable_datetime', 'limitations_note' => 'encrypted', 'submitted_at' => 'immutable_datetime', 'verified_at' => 'immutable_datetime', 'retention_until' => 'immutable_datetime', 'reviewed_at' => 'immutable_datetime'];
    }

    public function progressLabel(): string
    {
        if ($this->audit_id === null) {
            if (($this->approval['kind'] ?? '') === 'rejected') {
                return 'Odmítnuto';
            }
            return $this->approved_at !== null && $this->approved_at->greaterThan(now()->subMinutes(30)) ? 'Schváleno' : 'Čeká na schválení';
        }
        return match ($this->getAttribute('audit_status')) {
            'pending', 'queued' => 'Čeká ve frontě',
            'running' => $this->getAttribute('audit_stage') === 'browser' ? 'Probíhá browserová analýza' : 'Probíhá HTTP audit',
            'completed', 'partial' => $this->reviewed_at === null ? 'Připraveno ke kontrole' : 'Schváleno pro předání',
            'failed' => 'Selhalo', 'cancelled' => 'Zrušeno', 'expired' => 'Expirováno', default => 'Stav není dostupný',
        };
    }
}
