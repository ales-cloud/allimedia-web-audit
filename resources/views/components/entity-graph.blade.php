@props(['graph'])
<section class="border-b border-zinc-200 py-6" aria-labelledby="entity-title" data-entity-graph>
    <h2 id="entity-title" class="font-display text-xl font-semibold">Graf strukturovaných entit</h2>
    <p class="mt-2 text-sm text-zinc-600">Vztahy z uložených dat, bez externího ověřování. Skutečná jména a URL nebyla z důvodu minimalizace osobních údajů uložena; popisky označují typ a pořadí, nikoli skutečný název. Grafy jednotlivých stránek neslučujeme domnělými vazbami.</p>
    <script type="application/json" data-entity-payload>@json($graph)</script>
    <div class="mt-4 flex flex-wrap items-end gap-3">
        <div><label class="block text-sm font-semibold" for="entity-page">Stránka</label><select class="field" id="entity-page" data-entity-page>@foreach($graph['pages'] ?? [] as $page)<option value="{{ $loop->index }}">Stránka {{ $page['number'] }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-semibold" for="entity-selection">Entita</label><select class="field max-w-64" id="entity-selection" data-entity-selection></select></div>
        <button type="button" class="h-12 w-12 rounded border border-zinc-300" data-entity-tool="zoom-in" title="Přiblížit graf" aria-label="Přiblížit graf"><i data-lucide="zoom-in" class="icon mx-auto" aria-hidden="true"></i></button>
        <button type="button" class="h-12 w-12 rounded border border-zinc-300" data-entity-tool="zoom-out" title="Oddálit graf" aria-label="Oddálit graf"><i data-lucide="zoom-out" class="icon mx-auto" aria-hidden="true"></i></button>
        <button type="button" class="h-12 w-12 rounded border border-zinc-300" data-entity-tool="fit" title="Zobrazit celý graf" aria-label="Zobrazit celý graf"><i data-lucide="maximize" class="icon mx-auto" aria-hidden="true"></i></button>
    </div>
    <div class="mt-4 h-[420px] w-full border-y border-zinc-200" data-entity-canvas aria-hidden="true"></div>
    <p class="mt-3 text-sm" role="status" data-entity-detail></p>
    <details class="mt-4"><summary class="min-h-12 cursor-pointer py-3 font-semibold">Textový přehled entit a vztahů</summary>
        @forelse($graph['pages'] ?? [] as $page)<h3 class="mt-4 font-semibold">Stránka {{ $page['number'] }}</h3>
            @if($page['limited'])<p class="mt-2 text-sm">Zobrazený vzorek je omezen na 200 uzlů a 500 vztahů.</p>@endif
            @if($page['conflicts'] > 0)<p class="mt-2 text-sm">Pozorované konflikty: {{ $page['conflicts'] }}. U starších dat nemusí být uložen konkrétní dotčený uzel.</p>@endif
            <ul class="mt-3 space-y-2 text-sm">@forelse($page['nodes'] as $node)<li>{{ $node['label'] }} · {{ $node['isolated'] ? 'Izolovaná entita' : 'Propojená entita' }}{{ $node['conflict'] ? ' · Konflikt deklarací' : '' }}</li>@empty<li>Žádné bezpečně uložené entity.</li>@endforelse</ul>
            <ul class="mt-3 space-y-2 text-sm">@foreach($page['edges'] as $edge)<li>{{ collect($page['nodes'])->firstWhere('id',$edge['source'])['label'] }} → {{ $edge['relation'] }} → {{ collect($page['nodes'])->firstWhere('id',$edge['target'])['label'] }}</li>@endforeach</ul>
        @empty<p class="text-sm">Entity graph nebyl bezpečně uložen. Web kvůli vizualizaci znovu nestahujeme.</p>@endforelse
    </details>
</section>
