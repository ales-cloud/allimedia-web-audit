<x-layout title="Browserové úlohy | Allimedia Web Audit">
    <section class="mx-auto max-w-6xl px-5 pt-10 sm:px-8">
        <h1 class="font-display text-2xl font-bold">Browserové úlohy</h1>
        <dl class="mt-6 grid gap-4 border-y border-zinc-200 py-5 sm:grid-cols-3">
            <div><dt class="text-sm text-zinc-600">Browser worker</dt><dd class="mt-1 font-semibold">{{ $worker }}</dd></div>
            <div><dt class="text-sm text-zinc-600">Samostatná fronta</dt><dd class="mt-1 font-semibold">{{ $queue }}</dd></div>
            <div><dt class="text-sm text-zinc-600">Resource broker</dt><dd class="mt-1">{{ $broker }}</dd></div>
        </dl>
        <form method="get" class="mt-6 flex flex-wrap items-end gap-3">
            <div><label for="browser-status" class="block text-sm font-semibold">Stav úlohy</label><select id="browser-status" name="status" class="mt-2 min-h-12 max-w-full rounded border border-zinc-300 px-3"><option value="">Všechny stavy</option>@foreach($labels as $value => $label)<option value="{{ $value }}" @selected($selected === $value)>{{ $label }} ({{ $counts[$value] ?? 0 }})</option>@endforeach</select></div>
            <button class="button" type="submit"><i data-lucide="filter" class="icon" aria-hidden="true"></i>Filtrovat</button>
        </form>
        <div class="mt-6 overflow-x-auto" role="region" aria-label="Přehled browserových úloh" tabindex="0">
            <table class="w-full min-w-[800px] text-left text-sm"><caption class="sr-only">Browserové úlohy mých auditů</caption><thead class="border-b border-zinc-300"><tr><th scope="col" class="py-3 pr-4">Audit</th><th scope="col" class="py-3 pr-4">Stav</th><th scope="col" class="py-3 pr-4">Doba</th><th scope="col" class="py-3 pr-4">Prostředky</th><th scope="col" class="py-3">Akce</th></tr></thead><tbody>
                @forelse($tasks as $task)
                    @php($row = $presentation->task($task))
                    <tr class="border-b border-zinc-200 align-top"><td class="whitespace-nowrap py-4 pr-4"><a class="underline" href="{{ route('admin.reports.show', $row['audit_id']) }}">{{ $row['audit_id'] }}</a></td><td class="py-4 pr-4"><span class="font-semibold">{{ $row['label'] }}</span>@if($row['reason'])<p class="mt-1 max-w-64 text-zinc-600">{{ $row['reason'] }}</p>@endif</td><td class="whitespace-nowrap py-4 pr-4">{{ $row['duration_ms'] === null ? 'Neměřeno' : number_format($row['duration_ms'] / 1000, 2, ',', ' ').' s' }}</td><td class="py-4 pr-4"><dl class="min-w-36"><dt>CPU</dt><dd>{{ $row['resources']['cpu_usec'] === null ? 'Neměřeno' : number_format($row['resources']['cpu_usec'] / 1000000, 2, ',', ' ').' s' }}</dd><dt class="mt-1">RAM / procesy</dt><dd>{{ $row['resources']['memory_peak_sampled_bytes'] === null ? 'Neměřeno' : number_format($row['resources']['memory_peak_sampled_bytes'] / 1048576, 1, ',', ' ').' MiB' }} / {{ $row['resources']['pids_peak_sampled'] ?? 'Neměřeno' }}</dd></dl></td><td class="py-4">@if(in_array($row['status'], \App\Modules\Browser\BrowserTask::ACTIVE, true))<form method="post" action="{{ route('admin.browser.cancel', $row['id']) }}">@csrf<button type="submit" class="inline-flex h-12 w-12 items-center justify-center rounded border border-zinc-300 hover:bg-zinc-100" title="Zrušit tuto browserovou úlohu" aria-label="Zrušit tuto browserovou úlohu"><i data-lucide="square" class="icon" aria-hidden="true"></i></button></form>@endif</td></tr>
                @empty<tr><td colspan="5" class="py-10 text-center text-zinc-600">Žádné browserové úlohy v tomto výběru.</td></tr>@endforelse
            </tbody></table>
        </div>
        <div class="mt-6">{{ $tasks->links() }}</div>
        <p class="mt-6 text-sm text-zinc-600">Spotřeba je měřená v Docker cgroup rendereru. RAM a počet procesů jsou vzorkované hodnoty, nikoliv garantovaná maxima. Chybějící měření není nulová spotřeba.</p>
    </section>
</x-layout>
