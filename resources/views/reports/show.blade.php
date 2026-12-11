<x-layout :title="$audit->host.' | Allimedia Web Audit'">
    <div class="mx-auto max-w-6xl px-5 py-8 sm:px-8">
        <a href="{{ $administrator ? route('admin.dashboard') : route('home') }}" class="inline-flex min-h-11 items-center gap-2 text-sm"><i data-lucide="arrow-left" class="icon" aria-hidden="true"></i>{{ $administrator ? 'Administrace' : 'Úvodní stránka' }}</a>
        @if($audit->mode === 'fixture')<p class="mt-4 border-l-4 border-brand bg-zinc-50 p-4 text-sm leading-6"><strong>Ukázkový report z lokálních testovacích dat.</strong> Žádný skutečný web nebyl navštíven. Síťová měření nebyla provedena.</p>@endif
        @if(session('status'))<p class="mt-5 text-sm" role="status">{{ session('status') }}</p>@endif
        <header class="mt-7 flex flex-wrap items-start justify-between gap-5 border-b border-zinc-200 pb-7">
            <div class="min-w-0"><p class="text-sm text-zinc-600">{{ $audit->mode === 'internal' ? 'Interní report' : 'Úplný report' }}</p><h1 class="mt-2 break-all font-display text-3xl font-bold">{{ $audit->host }}</h1><p class="mt-3 text-sm text-zinc-600">{{ ($audit->completed_at ?? $audit->created_at)->timezone('Europe/Prague')->format('d. m. Y H:i') }} · Pravidla {{ $audit->rules_version }}</p></div>
            <div class="flex flex-wrap items-center gap-4"><strong class="border-l-4 border-brand pl-3 text-sm" role="status">{{ $labels[$audit->status] }}</strong>
                @if(!in_array($audit->status, ['completed','partial','failed','cancelled','expired']))
                    <a href="{{ route('report.show', $token) }}" class="p-3" aria-label="Obnovit průběh" title="Obnovit průběh"><i data-lucide="rotate-cw" class="icon" aria-hidden="true"></i></a>
                    @if($administrator && $audit->mode === 'internal')<form action="{{ route('admin.audits.cancel', $auditId) }}" method="post">@csrf<button class="min-h-11 px-3 text-sm underline" type="submit">Zrušit audit</button></form>@endif
                @endif
            </div>
        </header>
        @if($administrator)<a href="{{ route('admin.ai.export', $auditId) }}" class="mt-4 inline-flex min-h-11 items-center gap-2 text-sm underline"><i data-lucide="file-text" class="icon" aria-hidden="true"></i>Připravit podklady pro AI</a>@endif
        @if($administrator)<a href="{{ route('admin.pdf.show', $auditId) }}" class="ml-4 mt-4 inline-flex min-h-11 items-center gap-2 text-sm underline"><i data-lucide="download" class="icon" aria-hidden="true"></i>PDF report</a>@endif
        @if($administrator)<a href="{{ route('admin.reports.review', $auditId) }}" class="ml-4 mt-4 inline-flex min-h-11 items-center text-sm underline">Příprava klientského reportu</a>@endif
        @if(!$administrator)<form method="post" action="{{ route('report.lock', $token) }}" class="mt-4">@csrf<button type="submit" class="inline-flex min-h-11 items-center gap-2 text-sm underline"><i data-lucide="lock-keyhole" class="icon" aria-hidden="true"></i>Zamknout report v tomto prohlížeči</button></form>@endif
        <dl class="grid grid-cols-2 gap-5 border-b border-zinc-200 py-6 sm:grid-cols-4">
            <div><dt class="text-sm text-zinc-600">Zpracované URL</dt><dd class="mt-1 text-2xl font-semibold">{{ $audit->pages_processed }}</dd></div>
            <div><dt class="text-sm text-zinc-600">V pořádku</dt><dd class="mt-1 text-2xl font-semibold">{{ $checks->where('status','pass')->count() }}</dd></div>
            <div><dt class="text-sm text-zinc-600">Chyby a varování</dt><dd class="mt-1 text-2xl font-semibold">{{ $checks->whereIn('status',['fail','warning'])->count() }}</dd></div>
            <div><dt class="text-sm text-zinc-600">Nelze ověřit</dt><dd class="mt-1 text-2xl font-semibold">{{ $checks->whereIn('status',['unavailable','error'])->count() }}</dd></div>
        </dl>
        <p class="mt-3 text-sm text-zinc-600">Počty odpovídají výsledkům pravidel na jednotlivých stránkách, nikoli unikátním závadám. Sdílenou kontrolu počítáme jen jednou; ve více balíčcích se může zobrazit znovu.</p>
        <x-audit-transparency />
        <x-package-scores :scores="$scores ?? []" :date="$audit->completed_at" />
        <x-repair-plan :plan="$repairPlan ?? []" :categories="$audit->categories" />
        @if(in_array('aeo', $audit->categories))<x-entity-graph :graph="$entityGraph ?? ['pages'=>[]]" />@endif
        @if(in_array('technical', $audit->categories))<x-browser-report :sessions="$browserSessions ?? []" :assets="$browserAssets ?? []" :audit-id="$auditId" :state="$browserState ?? null" />@endif
        <section class="border-b border-zinc-200 py-6" aria-labelledby="strengths-title"><h2 id="strengths-title" class="font-display text-lg font-semibold">Co funguje dobře</h2>
            @if($checks->where('status','pass')->isNotEmpty())<ul class="mt-3 grid gap-2 text-sm sm:grid-cols-2">@foreach($checks->where('status','pass')->unique('rule_key')->take(6) as $successful)<li class="inline-flex items-start gap-2"><i data-lucide="check" class="icon shrink-0" aria-hidden="true"></i>{{ $names[$successful->rule_key] ?? 'Auditní kontrola' }} · V pořádku v části vzorku</li>@endforeach</ul>@else<p class="mt-3 text-sm">Ve vzorku zatím nejsou uložené úspěšné kontroly. Nevyvozujeme z toho kvalitu celého webu.</p>@endif
            @php($positiveSignals = $checks->filter(fn($check) => app(\App\Modules\Reports\ResultPresenter::class)->positiveSignal($check->presentation))->unique('rule_key')->take(6))
            @if($positiveSignals->isNotEmpty())<h3 class="mt-5 text-sm font-semibold">Přítomné obsahové a entitní signály</h3><ul class="mt-2 grid gap-2 text-sm sm:grid-cols-2">@foreach($positiveSignals as $signal)<li>{{ $names[$signal->rule_key] }} · {{ $signal->presentation->evidence['count'] }} výskytů na jedné stránce vzorku{{ $signal->presentation->heuristic ? ' · Orientační' : ' · Deklarace' }}</li>@endforeach</ul>@endif
            <p class="mt-3 text-sm text-zinc-600">Všechny úspěšné kontroly jsou dostupné níže. Informační obsahové a entitní signály popisují také přítomné prvky, ale neprokazují kvalitu či citování. Absence dobrovolného llms.txt není chyba a nemá bodovou sankci. Vlastní skóre jednotlivých balíčků vydáváme pouze při dostatku důkazů a pokrytí; jedno globální skóre webu nepočítáme.</p>
        </section>
        <section aria-labelledby="scope-title" class="border-b border-zinc-200 py-6"><h2 id="scope-title" class="font-display text-lg font-semibold">Rozsah a omezení</h2>
            <p class="mt-3 break-words text-sm leading-6">Hostname {{ $audit->host }}. Nejvýše {{ $audit->scope['max_pages'] }} stránek, hloubka {{ $audit->scope['max_depth'] }}. {{ $audit->mode === 'fixture' ? 'Pouze lokální HTML fixtures, bez robots.txt a síťových požadavků.' : 'Robots.txt respektován.' }} HTTP kontroly hodnotí zdrojové HTML; odkazy jsou vyhodnocené ve vzorku nejvýše 200 na stránku. Bezpečné veřejné cesty zobrazujeme, query a citlivé části redigujeme. Textové úryvky nemusí být uložené.</p>
            @if($audit->error_code)<p class="mt-2 text-sm font-semibold">Omezení zpracování: {{ \App\Modules\Reports\ReportVocabulary::reason($audit->error_code) }}</p>@endif
            <p class="mt-2 text-sm text-zinc-600">Neprovedeno: úplné živé browserové měření, externí broken links, PageSpeed a AI posouzení záměru. Případné izolované vykreslení HTML má vlastní podmínky uvedené výše. AEO signály jsou omezené zdrojovým HTML; nejde o oficiální E-E-A-T skóre ani záruku citování. Skóre jednotlivých balíčků má vlastní pokrytí a metodiku výše; jedno globální skóre nepočítáme. Platnost do {{ $audit->expires_at->timezone('Europe/Prague')->format('d. m. Y H:i') }}.</p>
        </section>
        <form method="get" class="grid gap-4 border-b border-zinc-200 py-5 sm:grid-cols-3" data-report-filters aria-label="Filtry výsledků">
            <div><label for="report-category" class="text-sm font-semibold">Oblast</label><select id="report-category" class="field" data-report-filter="category"><option value="all">Všechny dostupné oblasti</option>@foreach(['technical'=>'Zdraví webu','seo'=>'SEO','aeo'=>'AEO / GEO / LLMO'] as $key => $label)@if(in_array($key,$audit->categories))<option value="{{ $key }}">{{ $label }}</option>@endif@endforeach</select></div>
            <div><label for="report-status" class="text-sm font-semibold">Stav kontroly</label><select id="report-status" class="field" data-report-filter="status"><option value="all">Všechny výsledky</option>@foreach(['pass','fail','warning','info','unavailable','error','not_applicable'] as $state)<option value="{{ $state }}">{{ $labels[$state] }}</option>@endforeach</select></div>
            <div><label for="report-severity" class="text-sm font-semibold">Závažnost</label><select id="report-severity" class="field" data-report-filter="severity"><option value="all">Všechny závažnosti</option>@foreach(\App\Modules\Reports\ReportVocabulary::SEVERITIES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
            <div><label for="find-rule" class="text-sm font-semibold">Najít pravidlo v celém reportu</label><input id="find-rule" name="rule" value="{{ request('rule') }}" maxlength="100" class="field"></div><button class="min-h-11 self-end bg-brand px-4 font-semibold">Vyhledat pravidlo</button><p class="text-sm text-zinc-600 sm:col-span-3" role="status" data-filter-status></p>
        </form>
        <nav class="flex flex-wrap items-center gap-5 py-4 text-sm" aria-label="Stránkování všech měření"><span>{{ $pagination->total() }} výsledků · Strana {{ $pagination->currentPage() }} / {{ $pagination->lastPage() }}</span>@if($pagination->previousPageUrl())<a class="inline-flex min-h-11 items-center underline" href="{{ $pagination->previousPageUrl() }}">Předchozí měření</a>@endif @if($pagination->nextPageUrl())<a class="inline-flex min-h-11 items-center underline" href="{{ $pagination->nextPageUrl() }}">Další měření</a>@endif</nav>
        @foreach(['technical' => 'Zdraví webu a odkazy', 'seo' => 'SEO', 'aeo' => 'AEO / GEO / LLMO'] as $category => $label)
            @if(in_array($category, $audit->categories))
                <section class="py-7" data-report-category="{{ $category }}" aria-labelledby="category-{{ $category }}"><h2 id="category-{{ $category }}" class="font-display text-xl font-semibold">{{ $label }}</h2>
                    @php($previousGroup = null)
                    @forelse($visibleChecks->whereIn('rule_key', app(\App\Modules\Audit\PackageCatalog::class)->ids([$category]))->groupBy('rule_key') as $key => $group)
                        @php($currentGroup = \App\Modules\Reports\ReportVocabulary::group($key))
                        @if($currentGroup !== $previousGroup)<h3 class="mt-7 font-display text-base font-semibold">{{ $currentGroup }}</h3>@endif
                        @php($previousGroup = $currentGroup)
                        <details data-report-group class="mt-3 border-b border-zinc-200 pb-3"><summary class="flex min-h-12 cursor-pointer flex-wrap items-center justify-between gap-2 py-2 text-sm"><span><span class="font-semibold">{{ $names[$key] ?? $key }}</span><span class="mt-1 block text-zinc-600">{{ $labels[$group->first()->status] }} · {{ \App\Modules\Reports\ReportVocabulary::SEVERITIES[$group->first()->severity] ?? 'Neurčena' }} závažnost{{ $group->first()->presentation->heuristic ? ' · Orientační' : '' }}</span></span><span>{{ $group->where('status','pass')->count() }} v pořádku · {{ $group->whereIn('status',['fail','warning'])->count() }} upozornění · {{ $group->count() }} výsledků</span></summary>
                            @foreach($group as $check)
                                <article id="finding-{{ $category }}-{{ $check->id }}" data-report-result data-status="{{ $check->status }}" data-severity="{{ $check->severity }}" class="border-t border-zinc-100 py-4 text-sm"><h3 class="font-semibold">{{ $labels[$check->status] }} · Stránka {{ $pages->search(fn($page) => $page->id === $check->audit_page_id) + 1 }}</h3>
                                    <x-transparent-result :result="$check->presentation" />
                                </article>
                            @endforeach
                        </details>
                    @empty<p class="mt-4 text-sm text-zinc-600">Zatím nejsou dostupné provedené kontroly této oblasti.</p>@endforelse
                </section>
            @endif
        @endforeach
        @if(in_array('technical', $audit->categories))
            <section class="border-t border-zinc-200 py-6" aria-labelledby="technologies-title"><h2 id="technologies-title" class="font-display text-lg font-semibold">Detekované technologie</h2>
                <p class="mt-2 text-sm text-zinc-600">Pasivní signatury mohou být odstraněné, napodobené nebo zastaralé. Nezjištěná technologie není důkaz její nepřítomnosti.</p>
                <div class="mt-3 overflow-x-auto" tabindex="0" role="region" aria-labelledby="technologies-title"><table class="w-full min-w-[640px] text-left text-sm"><thead><tr class="border-b border-zinc-200"><th class="py-3 pr-3">Technologie</th><th class="pr-3">Kategorie</th><th class="pr-3">Důkaz</th><th class="pr-3">Jistota</th><th>Stránka</th></tr></thead><tbody>
                    @forelse($technologies as $technology)<tr class="border-b border-zinc-100"><td class="py-3 pr-3">{{ $technology['name'] }} <span class="block text-zinc-600">Verze: {{ $technology['version'] ?? 'Nezjištěno' }}</span></td><td class="pr-3">{{ \App\Modules\Reports\ReportVocabulary::TECH_CATEGORIES[$technology['category']] ?? 'Nezjištěna' }}</td><td class="pr-3">{{ $technology['source'] === 'style_banner' ? 'Hlavička vloženého CSS' : (\App\Modules\Reports\ReportVocabulary::TECH_SOURCES[$technology['source']] ?? 'Neověřený signál') }} @isset($technology['signature'])<code class="mt-1 block max-w-64 break-all text-xs">{{ $technology['signature'] }}</code>@endisset</td><td class="pr-3">{{ round($technology['confidence'] * 100) }} %</td><td>{{ $technology['page'] }}</td></tr>
                    @empty<tr><td colspan="5" class="py-4 text-zinc-600">Nezjištěno. Žádná technologie nebyla spolehlivě zjištěna.</td></tr>@endforelse
                </tbody></table></div>
            </section>
        @endif
        <section class="border-t border-zinc-200 pt-6"><h2 class="font-display text-lg font-semibold">Zpracované stránky</h2><div class="mt-3 overflow-x-auto"><table class="w-full text-left text-sm"><thead><tr class="border-b border-zinc-200"><th class="py-3 pr-3">Stránka</th><th class="pr-3">HTTP</th><th class="pr-3">Hloubka</th><th>Stav</th></tr></thead><tbody>
            @foreach($pages as $page)<tr class="border-b border-zinc-100"><td class="py-3 pr-3">{{ $loop->iteration }}</td><td class="pr-3">{{ $page->http_status ?? 'Nelze ověřit' }}</td><td class="pr-3">{{ $page->depth }}</td><td>{{ $labels[$page->status] ?? $page->status }}</td></tr>@endforeach
        </tbody></table></div></section>
    </div>
</x-layout>
