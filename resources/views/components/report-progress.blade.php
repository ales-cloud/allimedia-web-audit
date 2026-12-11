@props(['audit', 'token'])
@if(!in_array($audit->status, ['completed', 'partial', 'failed', 'cancelled', 'expired'], true))
    <section class="mt-6 border-y border-zinc-200 py-6" data-report-status="{{ route('report.status', $token) }}" aria-labelledby="progress-title">
        <h2 id="progress-title" class="font-display text-lg font-semibold">Průběh auditu</h2>
        <p class="mt-3 flex items-center gap-3 font-semibold" role="status" aria-live="polite"><i data-lucide="rotate-cw" class="icon" aria-hidden="true"></i><span data-status-label>{{ \App\Modules\Reports\ReportVocabulary::STATES[$audit->status] }}</span></p>
        <p class="mt-2 text-sm text-zinc-600" data-pages>{{ $audit->pages_processed }} zpracovaných URL · {{ $audit->pages_discovered }} objevených stránek</p>
    </section>
@endif
