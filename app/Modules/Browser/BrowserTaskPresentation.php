<?php

declare(strict_types=1);

namespace App\Modules\Browser;

final class BrowserTaskPresentation
{
    public const STATES = ['queued' => 'Čeká ve frontě', 'preparing' => 'Příprava', 'rendering' => 'Vykreslování', 'performance' => 'Výkonové měření', 'accessibility' => 'Přístupnost', 'screenshot' => 'Screenshot', 'saving' => 'Ukládání', 'completed' => 'Dokončeno', 'failed' => 'Selhalo', 'cancelled' => 'Zrušeno', 'expired' => 'Expirovalo'];

    private const REASONS = ['browser_timeout' => 'Vypršel čas vykreslování.', 'browser_queue_timeout' => 'Vypršel čas čekání ve frontě.', 'browser_lease_expired' => 'Worker nepotvrdil dokončení v časovém limitu.', 'browser_worker_interrupted' => 'Zpracování workeru bylo přerušeno.', 'browser_unavailable' => 'Browser worker není dostupný.', 'browser_busy' => 'Browser worker je obsazený.', 'browser_storage_failed' => 'Výsledky se nepodařilo uložit.', 'browser_task_stale' => 'Úloha ztratila platné oprávnění ke zpracování.', 'audit_cancelled' => 'Úloha byla zrušena.', 'audit_expired' => 'Audit expiroval.', 'audit_inactive' => 'Audit již není aktivní.', 'browser_disabled' => 'Browser je vypnutý.', 'sandbox_unavailable' => 'Sandbox nebyl ověřen.'];

    /** @return array<string, mixed> */
    public function task(BrowserTask $task): array
    {
        $resources = [];
        foreach (['cpu_usec', 'memory_peak_sampled_bytes', 'pids_peak_sampled', 'duration_ms'] as $key) {
            $value = $task->resources[$key] ?? null;
            $resources[$key] = is_int($value) && $value >= 0 && $value <= 2000000000 ? $value : null;
        }
        return ['id' => $task->id, 'audit_id' => $task->audit_id, 'status' => $task->status, 'label' => self::STATES[$task->status] ?? 'Neznámý stav',
            'reason' => $task->error_code === null ? null : (self::REASONS[$task->error_code] ?? match ($task->error_code) {
                'browser_input_failed' => 'Selhalo zpracování vstupu browseru.',
                'browser_navigation_failed' => 'Selhala navigace nebo načtení dokumentu přes broker.',
                'browser_measurement_failed' => 'Selhalo sbírání geometrie a výkonových pozorování.',
                'browser_accessibility_failed' => 'Selhalo automatické vyhodnocení přístupnosti.',
                'browser_screenshot_failed' => 'Selhalo pořízení nebo bezpečná optimalizace screenshotu.',
                'browser_invalid_response' => 'Výstup workeru neprošel bezpečnostní validací.',
                default => 'Browserová analýza nebyla dokončena; podrobnější důvod není uložený.',
            }),
            'duration_ms' => $task->duration_ms, 'resources' => $resources];
    }
}
