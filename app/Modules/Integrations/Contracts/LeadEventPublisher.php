<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Contracts;

interface LeadEventPublisher
{
    public function publish(string $outboxEventId): void;
}
