<x-layout title="Nový interní audit | Allimedia">
    <div class="mx-auto max-w-2xl px-5 py-10 sm:px-8">
        <a href="{{ route('admin.dashboard') }}" class="inline-flex items-center gap-2 text-sm"><i data-lucide="arrow-left" class="icon" aria-hidden="true"></i>Administrace</a>
        <h1 class="mt-7 font-display text-3xl font-bold">Nový interní audit</h1>
        <form method="post" action="{{ route('admin.audits.store') }}" class="mt-8 space-y-7">@csrf
            <div><label for="url" class="font-semibold">Výchozí URL</label><input id="url" name="url" type="url" required maxlength="2048" class="field" value="{{ old('url') }}"><x-form-errors /></div>
            <fieldset><legend class="mb-3 font-semibold">Oblasti auditu</legend>
                <label class="mr-6 inline-flex min-h-11 items-center gap-3"><input type="checkbox" name="categories[]" value="technical" checked>Zdraví webu</label>
                <label class="inline-flex min-h-11 items-center gap-3"><input type="checkbox" name="categories[]" value="seo" checked>SEO</label>
            </fieldset>
            <dl class="grid grid-cols-2 gap-3 border-y border-zinc-200 py-5 text-sm"><dt>Rozsah</dt><dd>Jeden hostname</dd><dt>Nejvýše stránek</dt><dd>{{ config('audit_pipeline.max_pages') }}</dd><dt>Hloubka</dt><dd>{{ config('audit_pipeline.max_depth') }}</dd><dt>Platnost reportu</dt><dd>48 hodin</dd></dl>
            <button class="button" type="submit" @disabled(!config('audit_pipeline.enabled') || !config('crawler.enabled'))><i data-lucide="search" class="icon" aria-hidden="true"></i>Spustit audit</button>
            @unless(config('audit_pipeline.enabled') && config('crawler.enabled'))<p class="text-sm text-zinc-600">Interní spouštění je vypnuté.</p>@endunless
        </form>
    </div>
</x-layout>
