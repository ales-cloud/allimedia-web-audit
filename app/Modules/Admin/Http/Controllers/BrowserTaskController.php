<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Audit\Audit;
use App\Modules\Browser\BrowserTask;
use App\Modules\Browser\BrowserTaskPresentation;
use App\Modules\Browser\BrowserTasks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BrowserTaskController
{
    public function index(Request $request): \Illuminate\Contracts\View\View
    {
        $input = $request->validate(['status' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(BrowserTaskPresentation::STATES))]]);
        $query = BrowserTask::query()->whereIn('audit_id', Audit::where('user_id', $request->user()->id)->select('id'));
        $counts = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        $tasks = $query->when($input['status'] ?? null, fn ($query, $status) => $query->where('status', $status))->orderByDesc('created_at')->simplePaginate(25)->withQueryString();
        $heartbeat = filter_var(Cache::store('redis')->get('browser:queue-heartbeat'), FILTER_VALIDATE_INT);
        $queue = !config('browser_audit.queue_enabled') ? 'Vypnutá' : ($heartbeat !== false && $heartbeat <= time() && $heartbeat >= time() - 60 ? 'Worker odpovídá' : 'Worker nepotvrdil dostupnost');
        $worker = 'Vypnutý';
        if (config('browser_audit.enabled')) {
            $data = app(\App\Modules\Browser\BrowserControl::class)->request('health');
            $worker = 'Nedostupný';
            if (($data['ok'] ?? false) === true) {
                $worker = ($data['sandbox'] ?? false) !== true ? 'Sandbox neověřený' : (($data['busy'] ?? false) ? 'Pracuje' : 'Připravený');
            }
        }
        return view('admin.browser-tasks', ['tasks' => $tasks, 'counts' => $counts, 'labels' => BrowserTaskPresentation::STATES, 'presentation' => new BrowserTaskPresentation(),
            'selected' => $input['status'] ?? '', 'worker' => $worker, 'queue' => $queue,
            'broker' => config('browser_audit.live_enabled') ? 'Živý transport nastaven; dostupnost ověřuje každá úloha' : 'Živý transport vypnutý']);
    }

    public function cancel(Request $request, BrowserTask $task, BrowserTasks $tasks): \Illuminate\Http\RedirectResponse
    {
        abort_unless(Audit::whereKey($task->audit_id)->where('user_id', $request->user()->id)->exists(), 404);
        $tasks->terminal($task->id, 'cancelled', 'audit_cancelled');
        DB::table('admin_audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'browser.cancel', 'correlation_id' => (string) Str::uuid(), 'created_at' => now()]);
        return redirect()->route('admin.browser.index')->with('status', 'Požadavek na zrušení byl zpracován. Dokončené výsledky zůstávají zachované.');
    }
}
