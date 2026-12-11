@props(['result'])
<div class="mt-3 grid gap-5 leading-6 lg:grid-cols-2">
    <section><h4 class="font-semibold">Výsledek</h4><p class="mt-1">{{ $result->result }}{{ $result->heuristic ? ' · Orientační heuristika' : '' }}</p><p class="mt-1 text-zinc-600">Závažnost: {{ \App\Modules\Reports\ReportVocabulary::SEVERITIES[$result->severity] ?? 'Neurčena' }}. Jistota: {{ $result->confidence === null ? 'Neurčena' : round($result->confidence * 100).' %' }}.</p></section>
    <section><h4 class="font-semibold">Jednoduché vysvětlení</h4><p class="mt-1">{{ $result->explanation }}</p></section>
    <section><h4 class="font-semibold">Proč to řešit</h4><p class="mt-1">{{ $result->importance }}</p></section>
    <section><h4 class="font-semibold">Důkaz / Jak jsme to zjistili</h4><p class="mt-1">{{ $result->method }}</p>
        @if($result->evidenceUnavailable)<p class="mt-2 text-zinc-600">{{ $result->evidenceUnavailable }}</p>@else
            <dl class="mt-3 grid gap-2 sm:grid-cols-2">@foreach($result->evidence as $metric => $value)<div class="min-w-0 break-words"><dt class="text-zinc-600">{{ \App\Modules\Reports\ReportVocabulary::metric($metric) }} <code class="text-xs">({{ $metric }})</code></dt><dd>{{ is_bool($value) ? ($value ? 'Ano' : 'Ne') : $value }}</dd></div>@endforeach</dl>
        @endif
        <p class="mt-3 break-all text-zinc-600">{{ $result->url }} · {{ $result->ruleId }} · Pravidla {{ $result->rulesVersion }}</p>
        <p class="mt-1 text-zinc-600">Čas vyhodnocení: {{ $result->performedAt ? \Carbon\CarbonImmutable::parse($result->performedAt)->timezone('Europe/Prague')->format('d. m. Y H:i:s') : 'Není uložený' }}. Čas síťového měření z tohoto údaje neodvozujeme.</p>
    </section>
    <section><h4 class="font-semibold">Nezávislé ověření</h4><p class="mt-1">{{ $result->manualVerification }}</p>
        @foreach($result->verification as $tool)<div class="mt-3 border-l-2 border-zinc-200 pl-3">
            @if($tool['url'])<a href="{{ $tool['url'] }}" target="_blank" rel="noopener noreferrer" class="font-semibold underline">{{ $tool['name'] }} <span class="sr-only">(nové okno)</span></a>@else<strong>{{ $tool['name'] }} · Pouze ruční ověření</strong>@endif
            <p>{{ $tool['description'] }}</p><p class="mt-1">{{ $tool['instructions'] }}</p><p class="mt-1 text-zinc-600">Adresu nepředvyplňujeme; kontrolu spouštíte ručně. Měření v jiném čase se může lišit.</p><p class="mt-1 text-zinc-600">Omezení: {{ $tool['limitations'] }}</p>
        </div>@endforeach
        @if(count($result->verification) === 0)<p class="mt-2 text-zinc-600">Pro tuto kontrolu nemáme vhodný nezávislý nástroj. Použijte uvedený ruční postup.</p>@endif
    </section>
    <section><h4 class="font-semibold">Doporučené řešení</h4><p class="mt-1 font-semibold">{{ $result->action }}</p><p class="mt-1">{{ $result->recommendation }}</p><ul class="mt-3 list-disc space-y-1 pl-5 text-zinc-600">@foreach($result->limitations as $limitation)<li>{{ $limitation }}</li>@endforeach</ul></section>
</div>
