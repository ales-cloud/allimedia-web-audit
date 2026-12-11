@props(['sessions', 'assets', 'auditId', 'state' => null])
<section class="mt-8 border-t border-zinc-200 pt-6" aria-labelledby="browser-title">
    <h2 id="browser-title" class="font-display text-xl font-semibold">Vykreslení, mobil a přístupnost</h2>
    @if ($sessions === [])
        <p class="mt-2 text-sm text-zinc-600">{{ $state['label'] ?? 'Browserové měření není dostupné' }}. {{ $state['reason'] ?? 'Důvod nebyl v historických datech zaznamenán.' }} Nejde o prokázanou chybu webu; chybějící měření omezuje závěr. PageSpeed Insights je vypnutý.</p>
    @else
        <p class="mt-2 text-sm text-zinc-600">Laboratorní pozorování izolovaného Chromium. Stav načtení a podmínky měření jsou uvedené zvlášť. Nejde o data reálných uživatelů, Lighthouse ani certifikaci WCAG. Chybějící nebo blokované zdroje nejsou automaticky chybou webu.</p>
        @foreach ($sessions as $session)
            <p class="mt-3 text-sm">Chromium {{ $session['engine'] }} · {{ $session['measured_at'] }} · axe-core 4.11.0</p>
            @foreach ($session['facts']['viewports'] ?? [] as $viewport)
                <h3 class="mt-4 font-semibold">{{ $viewport['width'] }} × {{ $viewport['height'] }} px</h3>
                <p class="mt-1 text-sm font-medium">{{ ($viewport['render_state'] ?? 'offline') === 'complete' ? 'Načtení pozorovaných povolených zdrojů dokončeno' : (($viewport['render_state'] ?? 'offline') === 'partial' ? 'Částečně načtená stránka; snímek není přesnou podobou celého živého webu' : 'Offline HTML bez podzdrojů') }}</p>
                <p class="mt-1 text-sm text-zinc-600">Metodika {{ $session['facts']['method_version'] ?? 'Neověřeno' }} · Snímek {{ $viewport['captured_at'] ?? $session['measured_at'] }}</p>
                <dl class="mt-2 grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                    @foreach (['fcp_ms' => 'FCP (ms)', 'lcp_ms' => 'Pozorované LCP (ms)', 'cls' => 'Pozorované CLS', 'ttfb_ms' => 'Síťové TTFB', 'inp_ms' => 'INP', 'long_tasks' => 'Dlouhé úlohy'] as $key => $label)
                        @php($metric = $viewport['metrics'][$key] ?? null)
                        <div><dt class="text-zinc-600">{{ $label }}</dt><dd>{{ $metric === null ? 'Neověřeno' : number_format($metric, $key === 'cls' ? 4 : 1, ',', ' ') }}</dd></div>
                    @endforeach
                </dl>
                <p class="mt-2 text-sm">Požadavky: {{ $viewport['network']['requested'] }}; blokované: {{ $viewport['network']['blocked'] }}; HTTP chyby: {{ $viewport['network']['errors'] ?? 0 }}. Není prokázána chyba blokovaných zdrojů. HTTP hlavičky a tělo: {{ $viewport['network']['transferred_bytes'] ?? 'Neověřeno' }} B; tělo: {{ $viewport['network']['decoded_bytes'] ?? 'Neověřeno' }} B. Nezahrnuje DNS, TLS ani veškerou síťovou režii.</p>
                <p class="mt-2 text-sm">Načtené prostředky: {{ $viewport['network']['successful'] }}; neukončené požadavky: {{ $viewport['network']['pending'] ?? 0 }}; JavaScriptové chyby: {{ $viewport['network']['script_errors'] }}. {{ ['errors_observed' => 'Byly pozorovány chyby JavaScriptu.', 'scripts_unavailable' => 'Některé skripty nebyly dostupné.', 'external_scripts_observed' => 'Bylo pozorováno načítání externích skriptů.', 'no_external_scripts_observed' => 'Nebylo pozorováno načítání externích skriptů.'][$viewport['network']['javascript_state'] ?? ''] ?? 'Stav skriptů nebyl zaznamenán.' }} Úplnost aplikačního JavaScriptového vykreslení nelze tímto prokázat.</p>
                @if(($viewport['network']['failures'] ?? []) !== [])
                    <details class="mt-2 text-sm"><summary class="cursor-pointer">Omezení načítání prostředků</summary><ul class="mt-2 list-disc pl-5">@foreach($viewport['network']['failures'] as $failure)<li>{{ ['stylesheet' => 'CSS', 'script' => 'JavaScript', 'image' => 'Obrázek', 'font' => 'Font', 'document' => 'Dokument', 'websocket' => 'WebSocket', 'xhr' => 'XHR', 'fetch' => 'Fetch'][$failure['type']] ?? 'Další prostředek' }}: {{ ['offline_resource_denied' => 'Offline režim nepovoluje podzdroje.', 'websocket_denied' => 'WebSocket je zakázaný.', 'navigation_denied' => 'Navigace není povolená.', 'http_resource_error' => 'Zdroj vrátil HTTP chybu.'][$failure['reason']] ?? 'Požadavek zamítla bezpečnostní politika nebo provozní limit brokeru.' }}</li>@endforeach</ul></details>
                @endif
                @if(isset($viewport['measurement']['proof']))<p class="mt-2 text-sm">Naměřený prvek {{ $viewport['measurement']['proof']['element'] }}: x {{ $viewport['measurement']['proof']['x'] }}, y {{ $viewport['measurement']['proof']['y'] }}, šířka {{ $viewport['measurement']['proof']['width'] }}, výška {{ $viewport['measurement']['proof']['height'] }} px. Identifikátor platí pouze pro toto vykreslení.</p>@endif
                @foreach($viewport['accessibility']['violations'] ?? [] as $violation)
                    @php($axeGroup = collect(\App\Modules\Checks\Technical\BrowserChecks::AXE)->search(fn ($ids) => in_array($violation['id'], $ids, true)))
                    <details class="mt-2 border-b border-zinc-200 pb-2 text-sm"><summary class="cursor-pointer">{{ \App\Modules\Checks\Technical\BrowserChecks::AXE_NAMES[$axeGroup] ?? 'Automatický nález přístupnosti' }} · {{ $violation['count'] }} nálezů</summary>
                        <p class="mt-1">Technické pravidlo axe-core: {{ $violation['id'] }}. WCAG: {{ implode(', ', array_map(fn ($tag) => substr($tag, 4, 1).'.'.substr($tag, 5, 1).'.'.substr($tag, 6), $violation['wcag'] ?? [])) ?: 'Bez konkrétního kritéria' }}. Ověřte ručně skutečný problém a relevantní výjimky.</p>
                        <p class="mt-1">{{ \App\Modules\Checks\Technical\BrowserChecks::AXE_SOLUTIONS[$axeGroup] ?? 'Porovnejte nález s dokumentací pravidla axe-core a ověřte jej klávesnicí a čtečkou obrazovky.' }}</p>
                        @foreach($violation['elements'] ?? [] as $element)<p>{{ $element['element'] }}: x {{ $element['x'] }}, y {{ $element['y'] }}, {{ $element['width'] }} × {{ $element['height'] }} px.</p>@endforeach
                    </details>
                @endforeach
            @endforeach
        @endforeach
        @if ($assets !== [])
            <h3 class="mt-5 font-semibold">Privátní obrazové důkazy</h3>
            <p class="mt-1 text-sm text-zinc-600">Snímky mohou obsahovat osobní údaje. Jsou dostupné pouze vlastníkovi auditu s MFA a mažou se s reportem.</p>
            <div class="mt-3 grid gap-4 md:grid-cols-2">
                @foreach ($assets as $asset)
                    <figure class="min-w-0">
                        <a href="{{ route('admin.browser.asset', ['audit' => $auditId, 'asset' => $asset['id'], 'download' => 1]) }}" class="text-sm underline">Stáhnout {{ $asset['width'] }} × {{ $asset['height'] }} px</a>
                        <img src="{{ route('admin.browser.asset', ['audit' => $auditId, 'asset' => $asset['id']]) }}" width="{{ $asset['width'] }}" height="{{ $asset['height'] }}" alt="Naměřený snímek vykreslení {{ $asset['viewport'] }}" class="mt-2 h-auto max-w-full border border-zinc-200" loading="lazy">
                        <figcaption class="mt-1 text-sm text-zinc-600">{{ $asset['type'] === 'preview_screenshot' ? 'Optimalizovaný náhled původního screenshotu' : ($asset['type'] === 'full_screenshot' ? 'Celostránkový snímek' : ($asset['type'] === 'proof_screenshot' ? 'Skutečný výřez naměřeného prvku' : 'Viewportový snímek')) }} · {{ $asset['viewport'] }} · Zdrojový viewport {{ $asset['source_width'] ?? 'neurčeno' }} × {{ $asset['source_height'] ?? 'neurčeno' }} px · {{ ($asset['render_state'] ?? 'offline') === 'complete' ? 'Načtené povolené zdroje' : (($asset['render_state'] ?? 'offline') === 'partial' ? 'Částečné načtení' : 'Offline HTML') }}</figcaption>
                    </figure>
                @endforeach
            </div>
        @endif
    @endif
</section>
