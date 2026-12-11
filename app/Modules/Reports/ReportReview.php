<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, array<string, string>>|null $decisions
 * @property \Carbon\CarbonImmutable|null $approved_at
 */
final class ReportReview extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['summary' => 'encrypted', 'decisions' => 'encrypted:array', 'approved_at' => 'immutable_datetime'];
    }
}
