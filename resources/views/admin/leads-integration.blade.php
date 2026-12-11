<x-layout title="Integrace Allimedia Leads">
    <main class="mx-auto max-w-5xl px-4 py-8">
        <h1 class="font-display text-2xl font-bold">Integrace Allimedia Leads</h1>
        <p class="my-4">Propojení: {{ config('leads_integration.enabled') && config('leads_integration.legal_approved') ? 'Povolené' : 'Vypnuté' }}. Ověření e-mailu není marketingový souhlas. Přenášejí se pouze kontakty s potvrzeným souhlasem a platnou retencí.</p>
        <form method="POST" action="{{ route('admin.leads-integration.create') }}" class="mb-8 flex flex-wrap items-end gap-3">
            @csrf
            <label>Název identity <input name="name" required maxlength="80" class="block rounded border p-2"></label>
            <button class="rounded bg-brand px-4 py-2 font-semibold text-zinc-950">Vytvořit identitu a stáhnout přístupový soubor</button>
        </form>
        <table class="w-full text-left"><thead><tr><th>Název</th><th>Platnost do</th><th>Stav</th><th>Akce</th></tr></thead><tbody>
            @foreach($identities as $identity)
                <tr class="border-t"><td class="py-3">{{ $identity->name }}</td><td>{{ $identity->expires_at }}</td><td>{{ $identity->revoked_at ? 'Odvolaná' : 'Vydaná' }}</td><td>
                    @unless($identity->revoked_at)
                        <form method="POST" action="{{ route('admin.leads-integration.revoke', $identity) }}">@csrf<button class="rounded border px-3 py-1">Odvolat přístup</button></form>
                    @endunless
                </td></tr>
            @endforeach
        </tbody></table>
        {{ $identities->links() }}
    </main>
</x-layout>
