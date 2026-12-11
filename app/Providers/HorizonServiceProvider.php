<?php

declare(strict_types=1);

namespace App\Providers;

final class HorizonServiceProvider extends \Laravel\Horizon\HorizonServiceProvider
{
    protected function registerRoutes(): void
    {
        // Fronty spravuje CLI. Výchozí anglické rozhraní nenaplňuje český branding projektu.
    }
}
