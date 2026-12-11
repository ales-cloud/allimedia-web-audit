@props(['plan', 'categories'])
<section class="border-b border-zinc-200 py-6" aria-labelledby="repair-title"><h2 id="repair-title" class="font-display text-xl font-semibold">Doporučený plán úprav</h2>
    <ol class="mt-4 space-y-5">@forelse($plan as $item)
        @php($package = collect($categories)->first(fn($category) => in_array($item['rule'], app(\App\Modules\Audit\PackageCatalog::class)->ids([$category]))) )
        <li><h3 class="font-semibold">{{ $item['label'] }} · {{ $item['name'] }}</h3><p class="mt-2 text-sm">{{ $item['why'] }}</p><p class="mt-2 text-sm">{{ $item['recommendation'] }}</p>
            @if($item['manual'])<p class="mt-2 text-sm text-zinc-600">Nejprve ručně posoudit účel a kontext; nejde o automaticky potvrzenou závadu.</p>@endif
            <ul class="mt-2 text-sm">@foreach($item['pages'] as $page)<li class="break-words">Stránka {{ $page['number'] }} · {{ $page['url'] }}</li>@endforeach</ul>
            <a class="mt-2 inline-block py-2 text-sm underline" href="{{ request()->url().'?'.http_build_query(['rule'=>$item['rule']]).'#finding-'.$package.'-'.$item['check_id'] }}">Detail nálezu a technický důkaz</a>
        </li>
    @empty<li class="text-sm">V dostupných výsledcích nejsou problémy vyžadující plán oprav. Úspěšné i neprovedené kontroly jsou uvedeny samostatně.</li>@endforelse</ol>
</section>
