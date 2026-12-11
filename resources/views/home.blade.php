<x-layout>
    <div class="mx-auto max-w-6xl px-5 pt-12 sm:px-8 sm:pt-16">
        <p class="mb-4 inline-flex items-center gap-2 text-sm font-semibold text-zinc-600"><i data-lucide="shield-check" class="icon" aria-hidden="true"></i>Ověřitelné výsledky. Jasné souvislosti.</p>
        <h1 class="font-display text-3xl font-bold leading-tight sm:text-4xl">Allimedia Web Audit</h1>
        <p class="mt-4 max-w-2xl text-lg leading-relaxed text-zinc-600">Technické zdraví a dohledatelnost vašeho webu. Konkrétní nálezy, srozumitelná doporučení a poctivě přiznaný rozsah analýzy.</p>
        <p class="mt-5 max-w-2xl border-l-4 border-brand pl-4 text-sm leading-6">Veřejné audity připravujeme. Zadání nyní pouze ověříme, bez návštěvy vašeho webu. Ukázkový report vyhodnocuje jen lokální testovací data.</p>
        <div class="mt-10 border-t border-zinc-200 pt-10">
            <livewire:audit-setup />
        </div>
        @if($fixturesEnabled)
            <section class="mt-10 border-t border-zinc-200 py-8" aria-labelledby="example-title">
                <div class="grid gap-6 md:grid-cols-[1fr_auto] md:items-center">
                    <div><h2 id="example-title" class="font-display text-xl font-bold">Ukázkový report na lokálních datech</h2><p class="mt-3 max-w-2xl text-sm leading-6 text-zinc-600">Dvě pevné HTML stránky, skutečné vyhodnocení dostupných pravidel, žádné připojení k cizímu webu. Nejde o audit zadané adresy. Ověřovací zprávy zachytává pouze lokální Mailpit.</p></div>
                    <form method="post" action="{{ route('audits.fixture') }}">@csrf
                        <input type="hidden" name="request_key" value="{{ session('audit_request_key') }}">
                        <input type="hidden" name="categories[]" value="technical"><input type="hidden" name="categories[]" value="seo">
                        <button class="button" type="submit"><i data-lucide="file-text" class="icon" aria-hidden="true"></i>Vyzkoušet ukázkový report</button>
                    </form>
                </div>
                <x-form-errors />
            </section>
        @endif
    </div>
    <section class="mt-8 border-y border-zinc-200 bg-zinc-50" aria-labelledby="areas-overview"><div class="mx-auto max-w-6xl px-5 py-12 sm:px-8">
        <h2 id="areas-overview" class="font-display text-2xl font-bold">Co audit prověřuje</h2>
        <div class="mt-8 grid gap-8 md:grid-cols-3">
            <article><i data-lucide="shield-check" class="size-7" aria-hidden="true"></i><h3 class="mt-4 font-semibold">Zdraví webu</h3><p class="mt-3 text-sm leading-6 text-zinc-600">{{ app(\App\Modules\Audit\CategoryRegistry::class)->all()['technical']['count'] }} pravidel pro HTTP, TLS, bezpečnostní konfiguraci, dostupnost a technologie.</p></article>
            <article><i data-lucide="search" class="size-7" aria-hidden="true"></i><h3 class="mt-4 font-semibold">SEO</h3><p class="mt-3 text-sm leading-6 text-zinc-600">{{ app(\App\Modules\Audit\CategoryRegistry::class)->all()['seo']['count'] }} pravidel pro metadata, indexovatelnost, obrázky, hreflang, strukturovaná data a souvislosti mezi stránkami.</p></article>
            <article><i data-lucide="sparkles" class="size-7" aria-hidden="true"></i><h3 class="mt-4 font-semibold">AEO / GEO / LLMO</h3><p class="mt-3 text-sm leading-6 text-zinc-600">{{ app(\App\Modules\Audit\CategoryRegistry::class)->all()['aeo']['count'] }} pravidel pro AI robots, entity, obsahové a produktové signály. Heuristiky nezaručují citování ani kvalitu obsahu.</p></article>
        </div>
    </div></section>
    <section class="border-b border-zinc-200" aria-labelledby="honesty-title"><div class="mx-auto max-w-6xl px-5 py-12 sm:px-8">
        <h2 id="honesty-title" class="max-w-3xl font-display text-2xl font-bold">Nechceme shazovat váš web. Chceme vám ukázat fakta.</h2>
        <div class="mt-5 max-w-3xl space-y-4 text-sm leading-7 text-zinc-600">
            <p>Naším cílem není přesvědčovat vás, že potřebujete nový web. Chceme vám pomoci pochopit, v jakém stavu ten současný skutečně je.</p>
            <p>Proto náš audit stavíme na transparentnosti. U jednotlivých výsledků vysvětlujeme, co jsme zjistili, proč je to důležité a jak jsme k danému závěru dospěli. Kde je to možné, přikládáme konkrétní důkazy a odkazy na nezávislé nástroje, ve kterých si můžete výsledky sami ověřit.</p>
            <p class="font-semibold text-zinc-950">Žádné vymyšlené hodnoty. Žádné umělé snižování skóre. Žádné vytváření problémů tam, kde nejsou.</p>
            <p>Pokud je váš web v pořádku, náš audit to ukáže. A pokud odhalíme nedostatky, dozvíte se nejen to, co nefunguje správně, ale také proč na tom záleží a jak situaci řešit.</p>
            <p class="font-semibold text-zinc-950">Protože kvalitní audit nemá strašit. Má pomáhat dělat informovaná rozhodnutí.</p>
        </div>
    </div></section>
    <section class="mx-auto max-w-6xl px-5 py-12 sm:px-8" aria-labelledby="process-title">
        <h2 id="process-title" class="font-display text-2xl font-bold">Od adresy ke konkrétním doporučením</h2>
        <ol class="mt-8 grid gap-7 md:grid-cols-3"><li class="border-t-2 border-brand pt-4"><strong>01 · Omezený vzorek</strong><p class="mt-3 text-sm leading-6 text-zinc-600">Analýza má jasné limity. Zdrojové HTML nenahrazuje vykreslení v prohlížeči a nedostupné měření není chyba webu.</p></li><li class="border-t-2 border-brand pt-4"><strong>02 · Náhled bez e-mailu</strong><p class="mt-3 text-sm leading-6 text-zinc-600">Souhrn a několik konkrétních nálezů pro nejvýše dvě dostupné oblasti. Platnost 48 hodin od dokončení.</p></li><li class="border-t-2 border-brand pt-4"><strong>03 · Úplný report</strong><p class="mt-3 text-sm leading-6 text-zinc-600">Po ověření e-mailu kompletní dostupné výsledky vybraných oblastí. Pevná platnost 14 dní od dokončení. Export PDF připravujeme.</p></li></ol>
    </section>
    <section class="border-t border-zinc-200"><div class="mx-auto grid max-w-6xl gap-7 px-5 py-10 sm:px-8 md:grid-cols-2"><div><h2 class="font-display text-xl font-bold">Váš e-mail není marketingový souhlas</h2><p class="mt-3 text-sm leading-6 text-zinc-600">E-mail slouží k ověření přístupu k reportu. Marketing je dobrovolný a oddělený. <a href="{{ route('privacy') }}" class="underline underline-offset-4">Zpracování osobních údajů a výmaz</a>.</p></div><div><h2 class="font-display text-xl font-bold">Za projektem stojí Allimedia</h2><p class="mt-3 text-sm leading-6 text-zinc-600">Weby a digitální řešení s důrazem na funkčnost a srozumitelnost. <a href="https://allimedia.cz" rel="noreferrer noopener" class="underline underline-offset-4">Navštívit Allimedia.cz</a>.</p></div></div></section>
</x-layout>
