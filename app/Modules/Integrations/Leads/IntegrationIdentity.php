<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Leads;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @property \Carbon\CarbonImmutable $expires_at
 * @property \Carbon\CarbonImmutable|null $revoked_at
 */
final class IntegrationIdentity extends Model
{
    use HasUuids;

    protected $table = 'lead_integrations';
    protected $guarded = ['id'];
    protected $hidden = ['secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }
}
