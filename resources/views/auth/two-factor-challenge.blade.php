<x-layout title="Druhý faktor | Allimedia Web Audit">
    <div class="mx-auto max-w-md px-5 pt-16" x-data="{ recovery: false }">
        <h1 class="font-display text-2xl font-bold">Ověření přihlášení</h1>
        <form method="post" action="{{ route('two-factor.login.store') }}" class="mt-8">
            @csrf
            <div x-show="!recovery">
                <label for="code" class="text-sm font-semibold">Kód z ověřovací aplikace</label>
                <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" x-bind:disabled="recovery" x-bind:required="!recovery" class="field">
            </div>
            <div x-show="recovery" x-cloak>
                <label for="recovery-code" class="text-sm font-semibold">Obnovovací kód</label>
                <input id="recovery-code" name="recovery_code" autocomplete="off" x-bind:disabled="!recovery" x-bind:required="recovery" class="field">
            </div>
            <x-form-errors />
            <button class="button mt-6 w-full" type="submit">Ověřit přihlášení<i data-lucide="shield-check" class="icon" aria-hidden="true"></i></button>
        </form>
        <button type="button" @click="recovery = !recovery" class="mt-4 min-h-11 text-sm underline underline-offset-4" x-text="recovery ? 'Použít ověřovací aplikaci' : 'Použít obnovovací kód'">Použít obnovovací kód</button>
    </div>
</x-layout>
