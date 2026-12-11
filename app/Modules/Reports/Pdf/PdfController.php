<?php

declare(strict_types=1);

namespace App\Modules\Reports\Pdf;

use App\Modules\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

final class PdfController
{
    public function show(Audit $audit): \Illuminate\Contracts\View\View
    {
        $reports = PdfReport::where('audit_id', $audit->id)->orderByDesc('created_at')->get();
        $downloads = [];
        foreach ($reports->where('status', 'completed') as $report) {
            $downloads[$report->id] = URL::temporarySignedRoute('admin.pdf.download', min(now()->addMinutes(5), $audit->expires_at), ['audit' => $audit->id, 'pdf' => $report->id]);
        }
        return view('admin.pdf', compact('audit', 'reports', 'downloads'));
    }

    public function store(Audit $audit, Request $request, PdfTasks $tasks): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['packages' => ['required', 'array', 'min:1', 'max:3'], 'packages.*' => ['required', 'distinct', Rule::in($audit->categories)], 'variant' => ['sometimes', Rule::in(['client', 'technical'])]]);
        $tasks->enqueue($audit, $input['packages'], $input['variant'] ?? 'client');
        DB::table('admin_audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'report.pdf.queued', 'correlation_id' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now()]);
        return redirect()->route('admin.pdf.show', $audit)->with('status', 'PDF úloha byla zařazena do privátní fronty.');
    }

    public function download(Audit $audit, PdfReport $pdf, PdfTasks $tasks): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless($pdf->audit_id === $audit->id && $pdf->status === 'completed', 404);
        $asset = DB::table('audit_assets')->where('id', $pdf->asset_id)->where('audit_id', $audit->id)->where('type', 'pdf')->where('expires_at', '>', now())->first();
        abort_unless($asset !== null && $asset->mime === 'application/pdf' && hash_equals($tasks->key($pdf), $asset->private_key), 404);
        $path = Storage::disk('local')->path($asset->private_key);
        abort_unless(is_file($path) && !is_link($path) && realpath(dirname($path)) === realpath(Storage::disk('local')->path('')).'/audits/'.$audit->id, 404);
        return Storage::disk('local')->download($asset->private_key, 'allimedia-web-audit.pdf', ['Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow, noarchive']);
    }
}
