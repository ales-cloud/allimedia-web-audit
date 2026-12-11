<?php

declare(strict_types=1);

namespace App\Modules\Audit\Enums;

enum Severity: string
{
    case Informational = 'informational';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Critical = 'critical';
}
