<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ManualController
{
    public function index(Request $request): \Illuminate\Contracts\View\View
    {
        $sources = ManualSource::where('user_id', $request->user()->id)->get();
        $freshIds = $sources->filter(fn (ManualSource $source): bool => app(ManualRegistry::class)->fresh($source))->modelKeys();
        $items = ManualRequest::whereIn('source_id', $freshIds)->where('retention_until', '>', now())
            ->leftJoin('audits', 'manual_requests.audit_id', '=', 'audits.id')->select('manual_requests.*', 'audits.status as audit_status', 'audits.stage as audit_stage')
            ->orderByDesc('manual_requests.created_at')->paginate(20);
        return view('admin.manual.index', ['sources' => $sources, 'items' => $items, 'publicKey' => app(SignedTransfer::class)->publicKey()]);
    }

    public function pair(Request $request, SignedTransfer $transfers): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['source_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:80'], 'public_key' => ['required', 'string', 'max:64'], 'confirm_pairing' => ['accepted']]);
        $transfers->pair($request->user(), $input['source_id'], $input['name'], $input['public_key']);
        $this->log($request, 'manual.source.paired');
        return redirect()->route('admin.manual.index')->with('status', 'Zdroj je spárovaný. Žádné připojení k WordPressu nebylo otevřené.');
    }

    public function import(Request $request, SignedTransfer $transfers): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['source_id' => ['required', 'uuid'], 'file' => ['required', 'file', 'max:128'], 'confirm_erasures' => ['sometimes', 'accepted']]);
        $source = ManualSource::whereKey($input['source_id'])->where('user_id', $request->user()->id)->firstOrFail();
        $file = $request->file('file');
        abort_unless($file instanceof \Illuminate\Http\UploadedFile && $file->isValid(), 422);
        $count = $transfers->import($source, $file->get(), $request->boolean('confirm_erasures'));
        $this->log($request, 'manual.requests.imported');
        return redirect()->route('admin.manual.index')->with('status', 'Importované žádosti: '.$count.'. Crawler nebyl spuštěný.');
    }

    public function show(ManualRequest $item, Request $request, ManualWorkflow $workflow): \Illuminate\Contracts\View\View
    {
        $workflow->authorize($item, $request->user());
        $audit = $item->audit_id ? $workflow->audit($item, $request->user()) : null;
        $target = $audit === null ? app(ManualApproval::class)->target($item) : null;
        $quotas = $target === null ? null : app(\App\Modules\Audit\AuditQuota::class)->snapshot($target['registered_domain']);
        $quality = $audit !== null && in_array($audit->status, ['completed', 'partial'], true) ? app(ManualQuality::class)->inspect($audit) : null;
        $pdfs = $audit === null ? collect() : \App\Modules\Reports\Pdf\PdfReport::where('audit_id', $audit->id)->where('status', 'completed')->orderByDesc('created_at')->get();
        $events = DB::table('manual_events')->where('manual_request_id', $item->id)->orderBy('id')->get();
        $auditEvents = $audit === null ? collect() : DB::table('audit_events')->where('audit_id', $audit->id)->orderBy('created_at')->get();
        $steps = $audit === null ? collect() : DB::table('audit_jobs')->where('audit_id', $audit->id)->orderBy('created_at')->limit(100)->get(['type', 'status', 'started_at', 'finished_at']);
        return view('admin.manual.show', compact('item', 'audit', 'target', 'quotas', 'quality', 'pdfs', 'events', 'auditEvents', 'steps'));
    }

    public function approve(ManualRequest $item, Request $request, ManualApproval $approval): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['authority_kind' => ['required', 'in:own,consent,legal'], 'authority_evidence' => ['required', 'string', 'min:10', 'max:1000'], 'confirm_scope' => ['accepted']]);
        $approval->approve($item, $request->user(), $input['authority_kind'], $input['authority_evidence']);
        $this->log($request, 'manual.target.approved');
        return redirect()->route('admin.manual.show', $item)->with('status', 'Cíl je schválený na 30 minut. Audit nebyl spuštěný.');
    }

    public function reject(ManualRequest $item, Request $request, ManualApproval $approval): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $approval->reject($item, $request->user(), $input['reason']);
        $this->log($request, 'manual.target.rejected');
        return redirect()->route('admin.manual.show', $item)->with('status', 'Cíl byl odmítnutý. Žádný audit se nespustil.');
    }

    public function start(ManualRequest $item, Request $request, ManualWorkflow $workflow): \Illuminate\Http\RedirectResponse
    {
        $request->validate(['confirm_authority' => ['accepted'], 'confirm_scope' => ['accepted']]);
        try {
            $workflow->start($item, $request->user());
        } catch (\App\Modules\Crawling\CrawlFailure $error) {
            throw \Illuminate\Validation\ValidationException::withMessages(['audit' => \App\Modules\Reports\ReportVocabulary::reason($error->reason)]);
        }
        $this->log($request, 'manual.audit.started');
        return redirect()->route('admin.manual.show', $item)->with('status', 'Audit čeká ve frontě. Jeho průběh můžete sledovat v reportu.');
    }

    public function review(ManualRequest $item, Request $request, ManualWorkflow $workflow): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['client_summary' => ['nullable', 'string', 'max:20000'], 'limitations_note' => ['nullable', 'string', 'max:2000'], 'confirm_review' => ['accepted']]);
        $summary = $input['client_summary'] ?? '';
        abort_if(strlen($summary) > 20000, 422);
        $workflow->review($item, $request->user(), $summary, $input['limitations_note'] ?? '');
        $this->log($request, 'manual.audit.reviewed');
        return redirect()->route('admin.manual.show', $item)->with('status', 'Kontrola potvrzená. Shrnutí nezměnilo auditní nálezy ani skóre.');
    }

    public function manifest(ManualRequest $item, Request $request, ManualWorkflow $workflow): \Illuminate\Http\Response
    {
        $input = $request->validate(['pdf_id' => ['nullable', 'uuid']]);
        $manifest = $workflow->manifest($item, $request->user(), $input['pdf_id'] ?? null);
        $this->log($request, 'manual.manifest.exported');
        return response(json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, $this->headers('application/json', 'allimedia-vysledek.json'));
    }

    public function summary(ManualRequest $item, Request $request, ManualWorkflow $workflow): \Illuminate\Http\Response
    {
        $workflow->authorize($item, $request->user());
        return response($item->client_summary ?? '', 200, $this->headers('text/plain; charset=UTF-8', 'allimedia-shrnuti.txt'));
    }

    /** @return array<string, string> */
    private function headers(string $type, string $name): array
    {
        return ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="'.$name.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];
    }

    private function log(Request $request, string $action): void
    {
        DB::table('admin_audit_logs')->insert(['user_id' => $request->user()->id, 'action' => $action, 'correlation_id' => (string) Str::uuid(), 'created_at' => now()]);
    }
}
