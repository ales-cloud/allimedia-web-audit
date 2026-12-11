<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

final class AiFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('AI požadavek nelze bezpečně dokončit.');
    }
}
