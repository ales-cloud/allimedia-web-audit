<x-layout title="Přihlášení | Allimedia Web Audit">
    <div class="mx-auto max-w-md px-5 pt-12">
        <a href="{{ route('home') }}" class="inline-flex min-h-11 items-center gap-2 text-sm"><i data-lucide="arrow-left" class="size-4" aria-hidden="true"></i>Zpět na úvod</a>
        <h1 class="mt-6 font-display text-2xl font-bold">Přihlášení do administrace</h1>
        <form method="post" action="{{ route('login.store') }}" class="mt-8">
            @csrf
            <label for="email" class="text-sm font-semibold">E-mail</label>
            <input id="email" name="email" type="email" autocomplete="username" value="{{ old('email') }}" required autofocus class="field">
            <label for="password" class="mt-5 block text-sm font-semibold">Heslo</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required class="field">
            <x-form-errors />
            <button type="submit" class="button mt-6 w-full">Přihlásit se<i data-lucide="arrow-right" class="icon" aria-hidden="true"></i></button>
        </form>
    </div>
</x-layout>
