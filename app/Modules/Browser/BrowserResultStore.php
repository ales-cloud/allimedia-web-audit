<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Reports\PrivateArtifacts;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class BrowserResultStore
{
    public function __construct(private PrivateArtifacts $artifacts)
    {
    }

    public function save(Audit $audit, string $pageId, BrowserObservation $observation, ?\Closure $guard = null, ?\Closure $commit = null, string $prefix = ''): void
    {
        $written = [];
        $assets = [];
        $attached = false;
        if (!preg_match('/^[a-zA-Z0-9-]{0,100}$/D', $prefix)) {
            throw new CrawlFailure('browser_storage_failed');
        }
        try {
            ($guard ?? static fn () => null)();
            if (DB::table('browser_sessions')->where('audit_page_id', $pageId)->where('audit_id', $audit->id)->exists()) {
                return;
            }
            // Souborový staging nesmí držet auditní zámek a blokovat zrušení.
            foreach ($observation->viewports as $viewport) {
                foreach ($viewport['files'] as $kind => $file) {
                    $disk = Storage::disk('local');
                    $disk->makeDirectory('audits/'.$audit->id);
                    $lock = $this->artifacts->lockDirectory($audit->id);
                    if (!is_resource($lock)) {
                        throw new CrawlFailure('browser_storage_failed');
                    }
                    try {
                        ($guard ?? static fn () => null)();
                        $assetId = (string) Str::uuid();
                        $path = 'audits/'.$audit->id.'/'.$prefix.$assetId.'.png';
                        $written[] = $path;
                        if (!$disk->put($path, $file, ['visibility' => 'private'])) {
                            throw new CrawlFailure('browser_storage_failed');
                        }
                    } finally {
                        fclose($lock);
                    }
                    $image = getimagesizefromstring($file);
                    $assets[] = ['id' => $assetId, 'audit_id' => $audit->id, 'type' => $kind,
                        'private_key' => $path, 'mime' => 'image/png', 'size' => strlen($file), 'viewport' => $viewport['key'],
                        'width' => $image[0], 'height' => $image[1], 'render_state' => $viewport['render_state'], 'captured_at' => $viewport['captured_at']];
                }
            }
            DB::transaction(function () use ($audit, $pageId, $observation, $assets, $guard, $commit, &$attached): void {
                $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
                ($guard ?? static fn () => null)();
                if ($current->expires_at->isPast() || in_array($current->status, AuditLifecycle::TERMINAL, true)
                    || !DB::table('audit_pages')->where('id', $pageId)->where('audit_id', $current->id)->exists()) {
                    throw new CrawlFailure('invalid_result_owner');
                }
                if (DB::table('browser_sessions')->where('audit_page_id', $pageId)->exists()) {
                    return;
                }
                if (DB::table('browser_sessions')->where('audit_id', $current->id)->count() >= config('browser_audit.max_urls')) {
                    throw new CrawlFailure('browser_session_limit');
                }
                $id = (string) Str::uuid();
                DB::table('browser_sessions')->insert(['id' => $id, 'audit_id' => $current->id, 'audit_page_id' => $pageId, 'status' => 'completed',
                    'engine_version' => $observation->engine, 'source' => $observation->source, 'observations' => Crypt::encryptString(json_encode($observation->facts(), JSON_THROW_ON_ERROR)),
                    'measured_at' => $observation->measuredAt, 'expires_at' => $current->expires_at, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($assets as $asset) {
                    DB::table('audit_assets')->insert($asset + ['browser_session_id' => $id, 'expires_at' => $current->expires_at, 'created_at' => now(), 'updated_at' => now()]);
                }
                ($commit ?? static fn () => null)();
                $attached = true;
            });
        } catch (\Throwable $exception) {
            foreach ($written as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
        if (!$attached) {
            foreach ($written as $path) {
                Storage::disk('local')->delete($path);
            }
        }
    }
}
