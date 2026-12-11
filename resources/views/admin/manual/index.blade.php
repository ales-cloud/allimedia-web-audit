<x-layout title="Ruční audity | Allimedia">
    <div class="mx-auto max-w-6xl px-5 py-10 sm:px-8">
        <a href="{{ route('admin.dashboard') }}" class="inline-flex min-h-11 items-center gap-2 text-sm"><i data-lucide="arrow-left" class="icon" aria-hidden="true"></i>Administrace</a>
        <h1 class="mt-6 font-display text-2xl font-bold">Ruční audity</h1>
        <p class="mt-4 text-sm">Lokální zpracování bez spojení s WordPressem. Import nikdy nespouští crawler.</p>
        <x-form-errors />
        @if(session('status'))<p role="status" class="mt-4 border-l-4 border-brand p-4">{{ session('status') }}</p>@endif
        <h2 class="mt-8 font-display text-lg font-semibold">Párování podpisů</h2>
        <p class="mt-3 text-sm">Veřejný klíč lokálního Laravelu pro vložení do WordPressu:</p><code class="mt-2 block break-all text-sm">{{ $publicKey }}</code>
        <form method="post" action="{{ route('admin.manual.pair') }}" class="mt-5 grid gap-4 sm:grid-cols-2">@csrf
            <div><label for="source-id">ID soukromého registru WordPressu</label><input id="source-id" class="field" name="source_id" required maxlength="36"></div>
            <div><label for="source-name">Název zdroje</label><input id="source-name" class="field" name="name" required maxlength="80"></div>
            <div class="sm:col-span-2"><label for="source-key">Samostatně ověřený veřejný klíč WordPressu</label><input id="source-key" class="field" name="public_key" required maxlength="64"></div>
            <label class="flex min-h-11 items-center gap-3 sm:col-span-2"><input type="checkbox" name="confirm_pairing" value="1" required>Ověřil jsem zdroj i klíč nezávisle na importovaném souboru</label>
            <button class="button justify-self-start"><i data-lucide="link" class="icon" aria-hidden="true"></i>Spárovat zdroj</button>
        </form>
        <h2 class="mt-10 font-display text-lg font-semibold">Import podepsaného JSON</h2>
        <form method="post" enctype="multipart/form-data" action="{{ route('admin.manual.import') }}" class="mt-5 space-y-4">@csrf
            <div><label for="import-source">Zdroj</label><select class="field" id="import-source" name="source_id" required>@foreach($sources as $source)<option value="{{ $source->id }}">{{ $source->name }}</option>@endforeach</select></div>
            <div><label for="import-file">Podepsané podklady (nejvýše 128 KiB)</label><input id="import-file" name="file" type="file" accept="application/json" required class="field"></div>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" name="confirm_erasures" value="1">Potvrzuji provedení přiložených výmazů také v lokální evidenci a souvisejících výsledcích</label>
            <button class="button"><i data-lucide="upload" class="icon" aria-hidden="true"></i>Importovat podklady</button>
        </form>
        <div class="mt-10 overflow-x-auto"><table class="w-full text-left text-sm"><caption class="sr-only">Importované žádosti</caption><thead><tr><th class="py-3 pr-4">Doména</th><th class="py-3 pr-4">Oblasti</th><th class="py-3 pr-4">Přiřazený audit</th><th class="py-3">Platnost podkladů</th></tr></thead><tbody>
        @foreach($items as $item)<tr class="border-t border-zinc-200"><td class="py-4 pr-4"><a class="underline" href="{{ route('admin.manual.show', $item) }}">{{ $item->domain }}</a></td><td class="py-4 pr-4">{{ implode(', ', array_map(fn($key) => ['technical'=>'Zdraví webu','seo'=>'SEO','aeo'=>'AEO / GEO / LLMO'][$key], $item->packages)) }}</td><td class="py-4 pr-4">{{ $item->progressLabel() }}</td><td class="py-4">{{ $item->retention_until->timezone(config('audit.display_timezone'))->format('d. m. Y H:i') }}</td></tr>@endforeach
        </tbody></table></div><div class="mt-5">{{ $items->links() }}</div>
    </div>
</x-layout>
