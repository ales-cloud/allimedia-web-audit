<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use Illuminate\Database\Eloquent\Model;

final class ManualSource extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
}
