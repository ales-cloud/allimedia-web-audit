<?php

declare(strict_types=1);

namespace App\Modules\Reports\Pdf;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property list<string> $packages
 * @property \Carbon\CarbonImmutable $deadline_at
 * @property \Carbon\CarbonImmutable|null $started_at
 * @property \Carbon\CarbonImmutable|null $finished_at
 * @property \Carbon\CarbonImmutable|null $dispatched_at
 */
final class PdfReport extends Model
{
    use HasUuids;

    public const ACTIVE = ['queued', 'running'];
    protected $guarded = ['id'];
    protected $hidden = ['fence', 'queue_token'];

    protected function casts(): array
    {
        return ['packages' => 'array', 'methodology' => 'array', 'deadline_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime', 'queue_recovered' => 'boolean'];
    }
}
