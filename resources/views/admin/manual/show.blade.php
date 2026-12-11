<x-layout title="Ruční audit | Allimedia">
    <div class="mx-auto max-w-4xl px-5 py-10 sm:px-8">
        <a href="{{ route('admin.manual.index') }}" class="inline-flex min-h-11 items-center gap-2 text-sm"><i data-lucide="arrow-left" class="icon" aria-hidden="true"></i>Ruční poptávky</a>
        <h1 class="mt-6 break-words font-display text-2xl font-bold">{{ $item->domain }}</h1>
        <dl class="mt-6 grid gap-3 border-y border-zinc-200 py-5 text-sm sm:grid-cols-2"><dt>Původní žádost</dt><dd class="break-all">{{ $item->request_id }}</dd><dt>Oblasti</dt><dd>{{ implode(', ', $item->packages) }}</dd><dt>Rozsah</dt><dd>HTTPS, jeden hostname, nejvýše {{ config('audit_pipeline.max_pages') }} URL, hloubka {{ config('audit_pipeline.max_depth') }}</dd><dt>Kontakt</dt><dd>Zůstává pouze ve WordPressu</dd></dl>
        <x-form-errors />@if(session('status'))<p role="status" class="mt-4">{{ session('status') }}</p>@endif
        @unless($audit)
        <h2 class="mt-8 font-display text-lg font-semibold">Schválení cíle</h2>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
            <dt>Normalizovaná URL</dt><dd class="break-all">{{ $target['url'] }}</dd>
            <dt>Povolený scope</dt><dd class="break-all">Pouze {{ $target['hostname'] }}, bez rozšíření na subdomény</dd>
            <dt>Metody</dt><dd>GET / HEAD, bez odesílání formulářů</dd>
            <dt>Rozpočet požadavků</dt><dd>{{ $target['max_requests'] }}, nejvýše {{ $target['host_minute'] }}/min na hostname a {{ $target['server_minute'] }}/min na IP</dd>
            <dt>Čas a rezervovaný přenos</dt><dd>{{ $target['max_seconds'] }} s / {{ round($target['max_bytes']/1048576, 1) }} MiB</dd>
            <dt>Souběh / přijetí domény</dt><dd>{{ $target['max_concurrent'] }} současně / {{ $target['domain_hour'] }} za hodinu</dd>
            <dt>Aktuální sdílené kvóty</dt><dd>{{ $quotas['active'] }} aktivních auditů, doména {{ $quotas['domain_active'] ? 'obsazená' : 'volná' }}, {{ $quotas['domain_hour'] }} přijetí v hodinovém okně</dd>
            <dt>Browser</dt><dd>{{ $target['browser'] ? 'Povolený lokálně, nejvýše jedna relace a jeden pokus' : 'Vypnutý; browserové kontroly nebudou provedené' }}</dd>
            <dt>Stav oprávnění</dt><dd>{{ $item->approved_at ? 'Evidovaný zdroj; před startem znovu ověřím platnost schválení' : 'Čeká na doložení a schválení' }}</dd>
        </dl>
        <form method="post" action="{{ route('admin.manual.approve', $item) }}" class="mt-6 space-y-4">@csrf
            <div><label for="authority-kind">Zdroj oprávnění</label><select id="authority-kind" name="authority_kind" class="field" required>@foreach(\App\Modules\Manual\ManualApproval::AUTHORITIES as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
            <div><label for="authority-evidence">Doklad nebo reference na souhlas včetně data</label><textarea id="authority-evidence" name="authority_evidence" minlength="10" maxlength="1000" rows="3" class="field" required>{{ $item->approval['evidence'] ?? '' }}</textarea></div>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" name="confirm_scope" value="1" required>Schvaluji uvedený hostname, oblasti a omezený pasivní rozsah</label>
            <button class="button"><i data-lucide="shield-check" class="icon" aria-hidden="true"></i>Schválit cíl bez spuštění</button>
        </form>
        <details class="mt-5 text-sm"><summary>Nejasné oprávnění nebo nepovolený rozsah</summary><form method="post" action="{{ route('admin.manual.reject', $item) }}" class="mt-4 space-y-3">@csrf<label for="rejection">Důvod odmítnutí</label><textarea id="rejection" name="reason" class="field" rows="2" minlength="10" maxlength="1000" required></textarea><button class="inline-flex min-h-11 items-center gap-2 underline"><i data-lucide="x" class="icon" aria-hidden="true"></i>Odmítnout bez spuštění</button></form></details>
        <form method="post" action="{{ route('admin.manual.start', $item) }}" class="mt-7 space-y-4">@csrf
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" name="confirm_authority" value="1" required>Potvrzuji doložené oprávnění provést audit</label>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" name="confirm_scope" value="1" required>Potvrzuji hostname, vybrané oblasti a uvedený omezený rozsah</label>
            <button class="button" @disabled(!$item->approved_at || !config('manual.live_enabled') || !config('crawler.enabled') || !config('audit_pipeline.enabled'))><i data-lucide="search" class="icon" aria-hidden="true"></i>Ručně spustit audit</button>
            @unless(config('manual.live_enabled') && config('crawler.enabled') && config('audit_pipeline.enabled'))<p class="text-sm text-zinc-600">Živé ruční audity jsou vypnuté. Veřejný audit zůstává vypnutý vždy.</p>@endunless
        </form>
        @else
        <p class="mt-5">Stav: {{ \App\Modules\Reports\ReportVocabulary::STATES[$audit->status] ?? 'Neznámý stav' }}. Fáze: {{ ['robots'=>'HTTP: robots.txt','sitemap'=>'HTTP: sitemap','llms'=>'HTTP: llms.txt','pages'=>'HTTP: stránky','images'=>'HTTP: obrázky a vyhodnocení','browser'=>'Browserová analýza'][$audit->stage] ?? 'Příprava nebo dokončení' }}. Report vyprší {{ $audit->expires_at->timezone(config('audit.display_timezone'))->format('d. m. Y H:i') }}.</p>
        @if($audit->error_code)<p class="mt-3 text-sm" role="status">Důvod omezení nebo selhání: {{ \App\Modules\Reports\ReportVocabulary::reason($audit->error_code) }}.</p>@endif
        <nav class="mt-5 flex flex-wrap gap-5 text-sm"><a class="inline-flex min-h-11 items-center gap-2 underline" href="{{ route('admin.reports.show', $audit) }}"><i data-lucide="file-text" class="icon" aria-hidden="true"></i>Report, důkazy a skóre</a><a class="inline-flex min-h-11 items-center gap-2 underline" href="{{ route('admin.pdf.show', $audit) }}"><i data-lucide="file-down" class="icon" aria-hidden="true"></i>Soukromé PDF</a><a class="inline-flex min-h-11 items-center gap-2 underline" href="{{ route('admin.ai.export', $audit) }}"><i data-lucide="clipboard" class="icon" aria-hidden="true"></i>Připravit podklady pro ChatGPT</a></nav>
        @unless(in_array($audit->status, \App\Modules\Audit\AuditLifecycle::TERMINAL))<form method="post" action="{{ route('admin.audits.cancel', $audit) }}" class="mt-4">@csrf<button class="inline-flex min-h-11 items-center gap-2 underline"><i data-lucide="square" class="icon" aria-hidden="true"></i>Zrušit audit</button></form>@endunless
        @if($quality)
        <section class="mt-8 border-y border-zinc-200 py-6">
            <h2 class="font-display text-lg font-semibold">Kontrola výsledků</h2>
            <p class="mt-3 text-sm">{{ $audit->pages_processed }} skutečně zpracovaných URL. Všechny šestibodové nálezy, heuristiky a důkazy jsou dostupné v reportu výše.</p>
            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">@foreach($quality['counts'] as $state=>$count)<dt>{{ \App\Modules\Reports\ReportVocabulary::STATES[$state] ?? 'Neověřeno' }}</dt><dd>{{ $count }}</dd>@endforeach</dl>
            <ul class="mt-4 space-y-2 text-sm">@foreach($quality['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
            <div class="mt-4 space-y-2 text-sm">@foreach($quality['report']->scores as $key=>$score)<p>{{ ['technical'=>'Zdraví webu','seo'=>'SEO','aeo'=>'AEO / GEO / LLMO'][$key] }}: {{ $score['value'] === null ? 'Skóre nevydáno' : $score['value'].' / 100' }} · Pokrytí {{ $score['coverage'] ?? 'Neurčeno' }} % · Metodika {{ $score['version'] }}</p>@endforeach</div>
            <div class="mt-4 grid gap-4 sm:grid-cols-2">@foreach($quality['assets'] as $asset)<figure><img class="h-auto w-full" src="{{ route('admin.browser.asset', ['audit'=>$audit, 'asset'=>$asset['id']]) }}" alt="Privátní screenshot {{ $asset['viewport'] }}" loading="lazy"><figcaption class="mt-2 text-sm">{{ $asset['viewport'] }} · {{ ['complete'=>'Pozorované povolené načtení','partial'=>'Částečné vykreslení, nikoli přesná podoba webu','offline'=>'Offline HTML, nikoli živý web'][$asset['render_state']] ?? 'Neurčeno' }}</figcaption></figure>@endforeach</div>
        </section>
        <form method="post" action="{{ route('admin.manual.review', $item) }}" class="mt-8 space-y-4">@csrf
            <label for="client-summary" class="font-semibold">Ruční klientské shrnutí</label><textarea id="client-summary" name="client_summary" maxlength="20000" rows="10" class="field">{{ $item->client_summary }}</textarea>
            <p class="text-sm text-zinc-600">Samostatný text v klientském PDF. Nemění původní nálezy ani skóre. Po změně vytvořte nové PDF.</p>
            <div><label for="limitations-note">Vysvětlení chybějících částí a omezení</label><textarea id="limitations-note" name="limitations_note" maxlength="2000" rows="4" class="field" @required($quality['issues'] !== [])>{{ $item->limitations_note }}</textarea></div>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" name="confirm_review" value="1" required>Zkontroloval jsem skutečné výsledky, důkazy a omezení</label>
            <button class="button"><i data-lucide="check" class="icon" aria-hidden="true"></i>Potvrdit kontrolu výsledků</button>
        </form>
        @if($item->reviewed_at)
        <form method="post" action="{{ route('admin.manual.manifest', $item) }}" class="mt-8 space-y-4">@csrf
            <div><label for="pdf-id">Dokončené PDF</label><select id="pdf-id" class="field" name="pdf_id"><option value="">Bez PDF (nedostupné)</option>@foreach($pdfs as $pdf)<option value="{{ $pdf->id }}">{{ $pdf->created_at->timezone(config('audit.display_timezone'))->format('d. m. Y H:i') }} · {{ implode(', ', $pdf->packages) }}</option>@endforeach</select></div>
            <button class="button"><i data-lucide="download" class="icon" aria-hidden="true"></i>Exportovat podepsaný manifest</button>
        </form>
        <form method="post" action="{{ route('admin.manual.summary', $item) }}" class="mt-4">@csrf<button class="inline-flex min-h-11 items-center gap-2 underline"><i data-lucide="file-text" class="icon" aria-hidden="true"></i>Stáhnout klientské shrnutí</button></form>
        @endif
        @endif
        @endunless
        <h2 class="mt-8 font-display text-lg font-semibold">Historie zpracování</h2>
        <ol class="mt-4 space-y-2 text-sm">@foreach($events as $event)<li>{{ \Carbon\CarbonImmutable::parse($event->created_at)->timezone(config('audit.display_timezone'))->format('d. m. Y H:i:s') }} · {{ ['imported'=>'Importováno','awaiting_approval'=>'Čeká na schválení','approved'=>'Cíl schválený','queued'=>'Čeká ve frontě','reviewed'=>'Report schválený pro předání'][$event->state] ?? 'Změna stavu' }}</li>@endforeach
        @foreach($auditEvents as $event)<li>{{ \Carbon\CarbonImmutable::parse($event->created_at)->timezone(config('audit.display_timezone'))->format('d. m. Y H:i:s') }} · {{ \App\Modules\Reports\ReportVocabulary::STATES[$event->type] ?? 'Krok auditní pipeline' }}</li>@endforeach</ol>
        @if($steps->isNotEmpty())<h3 class="mt-6 font-semibold">Provedené kroky HTTP pipeline</h3><ol class="mt-3 space-y-2 text-sm">@foreach($steps as $step)<li>{{ $step->started_at ? \Carbon\CarbonImmutable::parse($step->started_at)->timezone(config('audit.display_timezone'))->format('d. m. Y H:i:s') : 'Čas není dostupný' }} · {{ ['robots'=>'Robots.txt','sitemap'=>'Sitemap','llms'=>'llms.txt','pages'=>'HTTP stránka','images'=>'Obrázky a vyhodnocení','browser'=>'Browserová analýza'][$step->type] ?? 'Příprava' }} · {{ \App\Modules\Reports\ReportVocabulary::STATES[$step->status] ?? 'Neověřeno' }}</li>@endforeach</ol>@endif
    </div>
</x-layout>
