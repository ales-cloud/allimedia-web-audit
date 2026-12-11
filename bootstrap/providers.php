<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;

return [
    App\Providers\HorizonServiceProvider::class,
    AppServiceProvider::class,
    App\Providers\FortifyServiceProvider::class,
];
