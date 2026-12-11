<?php

declare(strict_types=1);

namespace App\Modules\Audit\Contracts;

use App\Modules\Audit\Data\CheckResult;
use App\Modules\Audit\Data\PageSnapshot;

interface AuditCheck
{
    public function id(): string;

    public function evaluate(PageSnapshot $page): CheckResult;
}
