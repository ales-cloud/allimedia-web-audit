<x-layout title="Potvrzení hesla | Allimedia Web Audit">
    <div class="mx-auto max-w-md px-5 pt-16">
        <h1 class="font-display text-2xl font-bold">Potvrzení hesla</h1>
        <p class="mt-4 text-sm leading-relaxed text-zinc-600">Před změnou zabezpečení zadejte své aktuální heslo.</p>
        <form method="post" action="{{ route('password.confirm.store') }}" class="mt-8">
            @csrf
            <label for="password" class="text-sm font-semibold">Heslo</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required autofocus class="field">
            <x-form-errors />
            <button class="button mt-6 w-full" type="submit">Potvrdit<i data-lucide="check" class="icon" aria-hidden="true"></i></button>
        </form>
    </div>
</x-layout>
