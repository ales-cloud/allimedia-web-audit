<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Audit\Audit;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class BrowserReport
{
    /** @return array{status: string, label: string, reason: string} */
    public function state(Audit $audit): array
    {
        $task = BrowserTask::where('audit_id', $audit->id)->latest('created_at')->first();
        $sessions = $this->sessions($audit);
        if ($sessions !== []) {
            $partial = collect($sessions)->contains(static function (array $s): bool {
                $viewports = $s['facts']['viewports'] ?? [];
                if ($s['source'] !== 'chromium_live' || !is_array($viewports) || $viewports === []) {
                    return true;
                }
                foreach ($viewports as $viewport) {
                    if (!is_array($viewport) || ($viewport['render_state'] ?? null) !== 'complete') {
                        return true;
                    }
                }
                return false;
            })
                || DB::table('audit_assets')->where('audit_id', $audit->id)->whereNotNull('browser_session_id')->where('render_state', '!=', 'complete')->exists();
            return ['status' => $partial ? 'partial' : 'completed', 'label' => $partial ? 'Částečně dokončeno' : 'Dokončeno', 'reason' => 'Podmínky načtení jsou uvedeny u uložené relace a screenshotů.'];
        }
        if ($task === null) {
            $planned = $audit->scope['browser_enabled'] ?? null;
            return ['status' => $planned === false ? 'skipped' : 'unavailable', 'label' => $planned === false ? 'Přeskočeno podle konfigurace' : 'Nedostupné',
                'reason' => $planned === false ? 'Uložená konfigurace browserové měření neplánovala.' : 'Není uložená úloha ani relace; historický důvod není doložen.'];
        }
        if (in_array($task->status, BrowserTask::ACTIVE, true)) {
            return ['status' => 'pending', 'label' => 'Čeká na zpracování', 'reason' => 'Úloha dosud nemá uložený konečný výsledek.'];
        }
        $code = $task->error_code;
        $reason = $code === 'browser_failed' ? 'Uložený kód browser_failed: vykonání selhalo; podrobnější příčina nebyla uložena.'
            : (app(BrowserTaskPresentation::class)->task($task)['reason'] ?? 'Relace není dostupná; mohla být odstraněna retencí, příčina není doložena.');
        $limited = in_array($code, ['browser_timeout', 'browser_busy', 'browser_queue_timeout', 'browser_artifact_limit'], true);
        return ['status' => $limited ? 'unavailable' : 'failed', 'label' => $limited ? 'Nedostupné kvůli limitům' : 'Selhalo', 'reason' => $reason];
    }

    /** @return list<array<string, mixed>> */
    public function sessions(Audit $audit): array
    {
        if (!in_array('technical', $audit->categories, true) || $audit->expires_at->isPast()) {
            return [];
        }
        return DB::table('browser_sessions')->where('audit_id', $audit->id)->where('expires_at', '>', now())->orderBy('created_at')->limit(1)->get()
            ->map(static function ($session): array {
                return ['id' => $session->id, 'status' => $session->status, 'engine' => $session->engine_version, 'source' => $session->source,
                    'measured_at' => $session->measured_at, 'facts' => $session->observations === null ? [] : json_decode(Crypt::decryptString($session->observations), true, 32, JSON_THROW_ON_ERROR)];
            })->all();
    }

    /** @return list<array<string, mixed>> */
    public function assets(Audit $audit): array
    {
        if (!in_array('technical', $audit->categories, true)) {
            return [];
        }
        $sessions = collect($this->sessions($audit))->keyBy('id');
        return DB::table('audit_assets')->where('audit_id', $audit->id)->whereNotNull('browser_session_id')->where('expires_at', '>', now())->orderBy('id')->limit(4)->get()
            ->map(static function ($a) use ($sessions): array {
                $viewport = [];
                $viewports = $sessions[$a->browser_session_id]['facts']['viewports'] ?? [];
                foreach (is_array($viewports) ? $viewports : [] as $candidate) {
                    if (is_array($candidate) && ($candidate['key'] ?? null) === $a->viewport) {
                        $viewport = $candidate;
                        break;
                    }
                }
                return ['id' => $a->id, 'viewport' => $a->viewport, 'width' => $a->width, 'height' => $a->height, 'type' => $a->type,
                    'source_width' => $viewport['width'] ?? null, 'source_height' => $viewport['height'] ?? null,
                    'render_state' => $a->render_state, 'captured_at' => $a->captured_at];
            })->all();
    }
}
