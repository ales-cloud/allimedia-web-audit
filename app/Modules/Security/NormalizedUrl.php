<?php

declare(strict_types=1);

namespace App\Modules\Security;

final readonly class NormalizedUrl
{
    public function __construct(public string $value, public string $host)
    {
    }
}
