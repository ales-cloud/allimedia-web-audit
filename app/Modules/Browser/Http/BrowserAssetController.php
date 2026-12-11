<?php

declare(strict_types=1);

namespace App\Modules\Browser\Http;

use App\Modules\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class BrowserAssetController
{
    public function __invoke(Audit $audit, string $asset, Request $request): StreamedResponse
    {
        abort_unless(in_array('technical', $audit->categories, true), 404);
        $file = DB::table('audit_assets')->where('id', $asset)->where('audit_id', $audit->id)->whereNotNull('browser_session_id')->where('expires_at', '>', now())->first();
        abort_unless($file !== null, 404);
        $expected = 'audits/'.$audit->id.'/'.$file->id.'.png';
        $allowed = hash_equals($expected, $file->private_key);
        if (!$allowed) {
            $task = \App\Modules\Browser\BrowserTask::where('audit_id', $audit->id)->where('status', 'completed')->first();
            if ($task !== null && $task->fence !== null) {
                $expected = 'audits/'.$audit->id.'/'.app(\App\Modules\Browser\BrowserTasks::class)->artifactPrefix($task).$file->id.'.png';
                $allowed = hash_equals($expected, $file->private_key);
            }
        }
        abort_unless($allowed && Storage::disk('local')->exists($file->private_key), 404);
        return Storage::disk('local')->response($file->private_key, 'allimedia-'.$file->viewport.'.png', [
            'Content-Type' => 'image/png', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer',
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }
}
