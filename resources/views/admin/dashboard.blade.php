<x-layout title="Administrace | Allimedia Web Audit">
    <div class="mx-auto max-w-6xl px-5 pt-12 sm:px-8">
        <h1 class="font-display text-2xl font-bold">Přehled auditů</h1>
        <a class="mt-5 inline-flex min-h-12 items-center gap-2 text-sm underline" href="{{ route('admin.manual.index') }}"><i data-lucide="folder-input" class="icon" aria-hidden="true"></i>Ruční poptávky z WordPressu</a>
        <a class="mr-3 mt-5 inline-flex min-h-12 items-center gap-2 text-sm underline" href="{{ route('admin.operations') }}"><i data-lucide="activity" class="icon" aria-hidden="true"></i>Provozní monitoring</a>
        <a class="mt-5 inline-flex min-h-12 items-center gap-2 text-sm underline" href="{{ route('admin.browser.index') }}"><i data-lucide="monitor" class="icon" aria-hidden="true"></i>Browserové úlohy</a>
        <a class="button mt-5" href="{{ route('admin.audits.create') }}"><i data-lucide="search" class="icon" aria-hidden="true"></i>Nový interní audit</a>
        <a class="ml-3 mt-5 inline-flex min-h-12 items-center gap-2 text-sm underline" href="{{ route('admin.leads') }}"><i data-lucide="users" class="icon" aria-hidden="true"></i>Evidence kontaktů</a>
        <p class="mt-5 border-l-4 border-brand bg-zinc-50 p-4 text-sm">Veřejné auditování není dostupné.</p>
        <div class="mt-8 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <caption class="sr-only">Posledních deset auditů</caption>
                <thead class="border-b border-zinc-300"><tr><th scope="col" class="py-4 pr-5">Doména</th><th scope="col" class="py-4 pr-5">Stav</th><th scope="col" class="py-4">Vytvořeno</th></tr></thead>
                <tbody>
                    @forelse($audits as $audit)
                        <tr class="border-b border-zinc-200"><td class="py-4 pr-5">@if($audit->report_token && $audit->user_id === auth()->id())<a class="underline" href="{{ route('report.show', $audit->report_token) }}">{{ $audit->host }}</a>@else{{ $audit->host }}@endif</td><td class="py-4 pr-5">{{ $labels[$audit->status] ?? 'Neznámý stav' }}</td><td class="py-4">{{ $audit->created_at->timezone(config('audit.display_timezone'))->format('d. m. Y H:i') }}</td></tr>
                    @empty
                        <tr><td colspan="3" class="py-14 text-center text-zinc-600">Zatím tu nejsou žádné audity.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-layout>
