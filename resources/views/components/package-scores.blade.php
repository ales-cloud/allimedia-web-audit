@props(['scores', 'date'])
<section class="border-b border-zinc-200 py-6" aria-labelledby="scores-title">
    <h2 id="scores-title" class="font-display text-xl font-semibold">Jak jsme skóre vypočítali?</h2>
    <p class="mt-2 text-sm text-zinc-600">Vlastní metodika Allimedia hodnotí pouze doložený analyzovaný vzorek, nikoli celý web. Nejde o oficiální metriku Google či AI poskytovatelů. Nedostupné a volitelné kontroly nejsou chyby.</p>
    <p class="mt-2 text-sm">Datum auditu: {{ $date?->timezone('Europe/Prague')->format('d. m. Y H:i') ?? 'Audit není dokončený' }}.</p>
    <div class="mt-5 grid gap-6 sm:grid-cols-3">
        @forelse($scores as $package => $score)
            <div><h3 class="font-semibold">{{ ['technical'=>'Zdraví webu','seo'=>'SEO','aeo'=>'AEO / GEO / LLMO'][$package] }}</h3>
                <p class="mt-2 text-xl font-bold">{{ $score['value'] === null ? 'Skóre nevydáno' : number_format($score['value'], 2, ',', ' ').' / 100' }}</p>
                <p class="mt-2 text-sm">Bodovací pokrytí způsobilých rodin: {{ $score['coverage'] === null ? 'Neuloženo' : number_format($score['coverage'], 1, ',', ' ').' %' }}. Bodováno {{ $score['evaluated_rules'] }} pravidel; vynecháno {{ $score['skipped_rules'] }}. Nejde o pokrytí všech kontrol ani celého webu.</p>
                @if($score['value'] !== null && (float)$score['value'] === 100.0)<p class="mt-2 text-sm">V bodovaných kontrolách nebyl zjištěn nedostatek. Výsledek nepokrývá všechny aspekty oblasti.</p>@endif
                <p class="mt-2 text-sm text-zinc-600">Metodika {{ $score['version'] }}. {{ $score['value'] === null ? 'Nedostatek relevantních dokončených kontrol nebo pokrytí.' : 'Skóre platí jen pro hodnocené kontroly.' }}</p>
                <details class="mt-3 text-sm"><summary class="min-h-12 cursor-pointer py-3 font-semibold">Podklady výpočtu</summary>
                    @foreach($score['influences'] as $influence)<p class="mt-2">Skupina {{ $influence['family'] }}, váha {{ $influence['weight'] }}, ztráta {{ $influence['loss_units'] }} jednotek.
                        @if($influence['check_id'])<a class="underline" href="{{ request()->url().'?'.http_build_query(['rule'=>$influence['rule'],'tab'=>'all']).(request()->routeIs('admin.reports.review') ? '#result-' : '#finding-'.$package.'-').$influence['check_id'] }}">Konkrétní nález</a>@endif</p>@endforeach
                    <ul class="mt-3 space-y-2">@foreach($score['skipped'] as $rule => $reasons)<li><code class="break-all">{{ $rule }}</code>: {{ implode(', ', array_map(fn($reason) => ['not_weighted'=>'Nebodované doporučení', 'not_computed'=>'Nevypočteno', 'not_applicable'=>'Nevztahuje se', 'unavailable'=>'Nedostupné', 'error'=>'Chyba měření', 'heuristic'=>'Nepotvrzená heuristika', 'optional'=>'Volitelné', 'purpose_unknown'=>'Neověřený záměr indexace', 'low_confidence'=>'Nízká jistota', 'missing_evidence'=>'Nedostatek důkazů'][$reason] ?? 'Nevydáno', $reasons)) }}</li>@endforeach</ul>
                </details>
            </div>
        @empty<p class="text-sm">Pro probíhající nebo expirovaný audit není skóre dostupné.</p>@endforelse
    </div>
</section>
