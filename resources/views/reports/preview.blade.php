<x-layout :title="$report->summary->host.' | Náhled reportu | Allimedia Web Audit'">
    @php($audit = $report->summary)
    <div class="mx-auto max-w-6xl px-5 py-9 sm:px-8">
        <a href="{{ route('home') }}" class="inline-flex min-h-11 items-center gap-2 text-sm"><i data-lucide="arrow-left" class="icon" aria-hidden="true"></i>Úvodní stránka</a>
        @if($audit->mode === 'fixture')<p class="mt-4 border-l-4 border-brand bg-zinc-50 p-4 text-sm leading-6"><strong>Ukázkový report z lokálních testovacích dat.</strong> Žádný skutečný web nebyl navštíven. Výsledky pocházejí ze dvou pevných HTML fixtures; síťová měření nebyla provedena.</p>@endif
        <header class="mt-8 border-b border-zinc-200 pb-7"><p class="text-sm text-zinc-600">Veřejný náhled reportu</p><h1 class="mt-2 break-all font-display text-3xl font-bold">{{ $audit->host }}</h1><p class="mt-3 text-sm text-zinc-600">{{ $audit->completed_at ? 'Dokončeno '.$audit->completed_at->timezone('Europe/Prague')->format('d. m. Y H:i') : 'Audit zatím není dokončený' }}</p><p class="mt-3 text-sm font-semibold">{{ $labels[$audit->status] }}</p></header>
        @if(session('status'))<p class="mt-5 border-l-4 border-brand p-4 text-sm leading-6" role="status">{{ session('status') }}</p>@endif
        <x-report-progress :audit="$audit" :token="$token" />
        <dl class="grid grid-cols-2 gap-6 border-b border-zinc-200 py-7 sm:grid-cols-4">
            <div><dt class="text-sm text-zinc-600">Analyzované URL</dt><dd class="mt-2 text-2xl font-semibold">{{ $audit->pages_processed }}</dd></div>
            <div><dt class="text-sm text-zinc-600">Úspěšné kontroly</dt><dd class="mt-2 text-2xl font-semibold">{{ $report->counts['pass'] ?? 0 }}</dd></div>
            <div><dt class="text-sm text-zinc-600">Varování</dt><dd class="mt-2 text-2xl font-semibold">{{ $report->counts['warning'] ?? 0 }}</dd></div>
            <div><dt class="text-sm text-zinc-600">Chyby webu</dt><dd class="mt-2 text-2xl font-semibold">{{ $report->counts['fail'] ?? 0 }}</dd></div>
        </dl>
        <x-audit-transparency />
        <section class="border-b border-zinc-200 py-7" aria-labelledby="scope-title"><h2 id="scope-title" class="font-display text-lg font-semibold">Rozsah a omezení</h2>
            <p class="mt-3 text-sm leading-6">Oblasti: {{ implode(', ', array_map(fn($key) => config('public_reports.categories.'.$key.'.label', 'Neznámá oblast'), $audit->categories)) }}. Nejvýše {{ $audit->scope['max_pages'] ?? 0 }} HTML stránek. Pouze zdrojové HTML, bez vykreslení JavaScriptu. Nejde o kompletní prověření celého webu.</p>
            <p class="mt-2 text-sm leading-6 text-zinc-600">Nelze ověřit: {{ ($report->counts['unavailable'] ?? 0) + ($report->counts['error'] ?? 0) }} výsledků. Neověřené měření není chyba webu. Počty se týkají výsledků pravidel, nikoli unikátních závad. Skórování není implementované.</p>
            <p class="mt-2 text-sm text-zinc-600">Platnost do {{ $audit->expires_at->timezone('Europe/Prague')->format('d. m. Y H:i') }}.</p>
        </section>
        <div class="grid gap-9 py-8 lg:grid-cols-[minmax(0,1fr)_minmax(0,380px)]">
            <section aria-labelledby="findings-title"><h2 id="findings-title" class="font-display text-xl font-bold">Vybrané nálezy</h2>
                @forelse($report->findings as $finding)<article class="border-b border-zinc-200 py-5"><p class="text-sm text-zinc-600">{{ $labels[$finding['status']] }}</p><h3 class="mt-1 font-semibold">{{ $finding['name'] }}</h3><p class="mt-3 text-sm leading-6">{{ $finding['explanation'] }}</p>@if($finding['recommendation'])<p class="mt-3 text-sm leading-6"><strong>Doporučení:</strong> {{ $finding['recommendation'] }}</p>@endif</article>
                @empty<p class="mt-5 text-sm leading-6 text-zinc-600">{{ in_array($audit->status, ['completed','partial'], true) ? 'V dostupném vzorku nejsou varování ani chyby vhodné pro náhled. To nepotvrzuje bezchybnost celého webu.' : 'Nálezy zatím nejsou dostupné.' }}</p>@endforelse
            </section>
            <section class="border-t border-zinc-200 pt-7 lg:border-t-0 lg:border-l lg:pl-8 lg:pt-0" aria-labelledby="unlock-title">
                <i data-lucide="lock-keyhole" class="size-7" aria-hidden="true"></i><h2 id="unlock-title" class="mt-3 font-display text-xl font-bold">Úplný report po ověření e-mailu</h2>
                <p class="mt-3 text-sm leading-6 text-zinc-600">Kompletní dostupné výsledky vybraných oblastí, technické důkazy a doporučené opravy. Přístup platí 14 dní od dokončení, nikoli od každého dalšího ověření.</p>
                <p class="mt-3 text-sm leading-6 text-zinc-600">E-mail použijeme k ověření přístupu a doplnění třetí oblasti z uložených podkladů. Nedostupné měření zůstane označené. Marketing není podmínkou. PDF připravujeme.</p>
                @if(in_array($audit->status, ['completed', 'partial'], true) && $mailAvailable)
                    <form method="post" action="{{ route('report.email', $token) }}" class="mt-5">@csrf
                        <label for="report-email" class="text-sm font-semibold">E-mail pro ověření</label><input id="report-email" name="email" type="email" required autocomplete="email" maxlength="254" class="field" aria-describedby="email-privacy">
                        <p id="email-privacy" class="mt-2 text-xs leading-5 text-zinc-600"><a href="{{ route('privacy') }}" class="underline underline-offset-4">Informace o zpracování osobních údajů</a>, verze {{ config('public_reports.privacy_version') }}.</p>
                        <label class="mt-5 flex items-start gap-3"><input name="marketing_consent" type="checkbox" value="1" class="mt-1 size-5 shrink-0"><span class="text-xs leading-5">{{ config('public_reports.consent_text') }}</span></label>
                        <div class="hidden" aria-hidden="true"><label>Webová stránka<input name="website" type="text" tabindex="-1" autocomplete="off"></label></div>
                        <button type="submit" class="button mt-5 w-full"><i data-lucide="mail" class="icon" aria-hidden="true"></i>Poslat ověřovací odkaz</button>
                        <x-form-errors />
                    </form>
                @else<p class="mt-5 text-sm font-semibold">{{ $mailAvailable ? 'Ověření bude dostupné po dokončení analýzy.' : 'Ověřování e-mailů pro veřejný provoz připravujeme.' }}</p>@endif
            </section>
        </div>
    </div>
</x-layout>
