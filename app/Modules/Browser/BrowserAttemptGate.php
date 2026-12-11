<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use Illuminate\Support\Facades\DB;

final class BrowserAttemptGate
{
    public function reserve(Audit $audit, float $elapsedSeconds = 0): bool
    {
        return DB::transaction(function () use ($audit, $elapsedSeconds): bool {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            $scope = $current->scope;
            $attempts = (int) ($scope['browser_attempts'] ?? 0);
            $window = (int) config('browser_audit.max_seconds') + 10;
            if (!config('browser_audit.enabled') || !in_array('technical', $current->categories, true)
                || $current->expires_at->isPast() || in_array($current->status, AuditLifecycle::TERMINAL, true)
                || $attempts >= (int) config('browser_audit.max_urls') || !is_finite($elapsedSeconds) || $elapsedSeconds < 0
                || $elapsedSeconds + $window > (int) config('browser_audit.max_audit_seconds')
                || $current->started_at === null || $current->started_at->addSeconds(config('audit_pipeline.max_seconds'))->lessThan(now()->addSeconds($window))) {
                return false;
            }
            // Rezervace zůstává spotřebovaná i po timeoutu nebo pádu rendereru.
            $scope['browser_attempts'] = $attempts + 1;
            $current->update(['scope' => $scope]);
            return true;
        });
    }
}
