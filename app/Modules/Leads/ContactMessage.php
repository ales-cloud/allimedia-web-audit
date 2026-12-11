<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array{email: string, url: string, purpose: string}|null $payload
 * @property \Carbon\CarbonImmutable $expires_at
 */
final class ContactMessage extends Model
{
    use HasUuids;

    public $timestamps = false;
    protected $guarded = ['id'];
    protected $hidden = ['payload'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'expires_at' => 'immutable_datetime'];
    }
}
