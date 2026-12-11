<div class="grid gap-12 lg:grid-cols-[minmax(0,1fr)_280px] lg:gap-16">
    <form wire:submit="prepare" class="min-w-0">
        <h2 class="font-display text-xl font-bold">Připravit audit</h2>
        <label for="audit-url" class="mt-7 block text-sm font-semibold">Adresa webu</label>
        <div class="relative">
            <input id="audit-url" type="url" wire:model="url" placeholder="https://www.vas-web.cz" autocomplete="url" maxlength="2048" required class="field" aria-describedby="url-hint{{ $errors->has('url') ? ' url-error' : '' }}" @if($errors->has('url')) aria-invalid="true" @endif>
        </div>
        <p id="url-hint" class="mt-2 text-sm text-zinc-600">Veřejná adresa včetně https:// nebo http://.</p>
        @error('url')<p id="url-error" class="error" role="alert">{{ $message }}</p>@enderror

        <fieldset class="mt-8" aria-describedby="areas-hint{{ $errors->has('categories') ? ' areas-error' : '' }}">
            <legend class="text-sm font-semibold">Oblasti auditu</legend>
            <p id="areas-hint" class="mt-2 text-sm text-zinc-600">Vyberte jednu nebo dvě oblasti.</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                @foreach($areas as $key => $area)
                    <label @class(['relative flex min-h-40 min-w-0 flex-col rounded-md border p-4 transition-colors', 'border-brand-dark bg-zinc-50' => in_array($key, $categories, true), 'border-zinc-300' => !in_array($key, $categories, true)])>
                        <span class="flex items-center justify-between gap-3">
                            <i data-lucide="{{ $area['icon'] }}" class="size-6" aria-hidden="true"></i>
                            <input type="checkbox" wire:model.live="categories" value="{{ $key }}" class="size-5 shrink-0" @disabled(!$area['available'] || (count($categories) >= 2 && !in_array($key, $categories, true)))>
                        </span>
                        <span class="mt-5 text-sm font-bold">{{ $area['label'] }}</span>
                        <span class="mt-2 text-xs leading-relaxed text-zinc-600">{{ $area['description'] }}</span>
                        <span class="mt-3 text-xs font-semibold">{{ $area['available'] ? $area['count'].' pravidel' : 'Připravujeme' }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
        @error('categories')<p id="areas-error" class="error" role="alert">{{ $message }}</p>@enderror
        @error('categories.*')<p class="error" role="alert">{{ $message }}</p>@enderror

        <div class="mt-7 flex flex-wrap items-center gap-4">
            <button type="submit" class="button" wire:loading.attr="disabled"><span wire:loading.remove wire:target="prepare">Ověřit zadání</span><span wire:loading wire:target="prepare">Ověřuji…</span><i data-lucide="arrow-right" class="icon" aria-hidden="true"></i></button>
            <span class="text-sm text-zinc-600">Bez e-mailu a bez registrace</span>
        </div>
        @if($normalizedUrl)
            <div role="status" class="mt-6 border-l-4 border-brand bg-zinc-50 p-5">
                <p class="font-semibold">Zadání je připravené</p>
                <p class="mt-2 break-all text-sm">{{ $normalizedUrl }}</p>
                <p class="mt-2 text-sm leading-relaxed text-zinc-600">Žádný sken nebyl spuštěn. Veřejné auditování zatím není dostupné.</p>
            </div>
        @endif
    </form>
    <aside aria-labelledby="scope-title" class="border-t border-zinc-200 pt-8 lg:border-t-0 lg:border-l lg:pl-8 lg:pt-0">
        <h2 id="scope-title" class="font-display text-lg font-bold">Rozsah veřejného auditu</h2>
        <dl class="mt-6 divide-y divide-zinc-200 text-sm">
            <div class="flex justify-between gap-3 py-4"><dt class="text-zinc-600">Oblasti bez e-mailu</dt><dd class="font-semibold">Nejvýše 2</dd></div>
            <div class="flex justify-between gap-3 py-4"><dt class="text-zinc-600">Plánovaný veřejný strop</dt><dd class="shrink-0 font-semibold">25 URL</dd></div>
            <div class="flex justify-between gap-3 py-4"><dt class="text-zinc-600">Platnost náhledu</dt><dd class="font-semibold">48 hodin</dd></div>
        </dl>
        <p class="mt-6 text-sm leading-relaxed text-zinc-600">Ověření e-mailu odemkne dostupné výsledky a platnost 14 dní od dokončení. Třetí oblast se dopočítá až po ověření z uložených podkladů; chybějící měření zůstane neověřené. PDF připravujeme.</p>
        <p class="mt-4 text-sm leading-relaxed text-zinc-600">Lokální ukázka používá pouze dvě pevné stránky. Neprovádí veřejný sken.</p>
        <p class="mt-4 text-sm leading-relaxed text-zinc-600">Zadání e-mailu není souhlas s marketingem.</p>
        <div class="mt-8 flex gap-3 border-t border-zinc-200 pt-6"><i data-lucide="lock-keyhole" class="icon" aria-hidden="true"></i><p class="text-sm leading-relaxed">Veřejné auditování se připravuje. Nyní lze pouze ověřit zadání.</p></div>
    </aside>
</div>
