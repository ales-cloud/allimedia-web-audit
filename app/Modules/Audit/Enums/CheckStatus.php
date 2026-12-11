<?php

declare(strict_types=1);

namespace App\Modules\Audit\Enums;

enum CheckStatus: string
{
    case Pass = 'pass';
    case Warning = 'warning';
    case Fail = 'fail';
    case Info = 'info';
    case NotApplicable = 'not_applicable';
    case Unavailable = 'unavailable';
    case Error = 'error';
}
