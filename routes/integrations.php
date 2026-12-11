<?php

declare(strict_types=1);

use App\Modules\Integrations\Leads\AuthenticateIntegration;
use App\Modules\Integrations\Leads\LeadsApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/integrations/leads/v1')->middleware(AuthenticateIntegration::class)->group(function (): void {
    Route::get('changes', [LeadsApiController::class, 'changes']);
    Route::get('snapshot', [LeadsApiController::class, 'snapshot']);
    Route::post('erase', [LeadsApiController::class, 'erase']);
});
