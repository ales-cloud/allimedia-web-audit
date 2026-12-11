<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property \Carbon\CarbonImmutable|null $verified_at
 * @property \Carbon\CarbonImmutable|null $verification_expires_at
 * @property \Carbon\CarbonImmutable $retention_until
 * @property \Carbon\CarbonImmutable|null $consented_at
 * @property list<string> $categories
 */
final class Lead extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['email', 'email_hash', 'verification_token_hash', 'pending_marketing_consent'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'marketing_consent' => 'boolean',
            'pending_marketing_consent' => 'boolean',
            'categories' => 'array',
            'report_expires_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'verification_expires_at' => 'immutable_datetime',
            'retention_until' => 'immutable_datetime',
            'consented_at' => 'immutable_datetime',
        ];
    }
}
