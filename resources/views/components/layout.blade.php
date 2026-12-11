@props(['title' => 'Allimedia Web Audit'])
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }}</title>
    <x-favicons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="flex min-h-screen flex-col">
    <a href="#content" class="sr-only z-50 bg-white p-3 focus:not-sr-only focus:absolute">Přejít k obsahu</a>
    <header class="border-b border-zinc-200">
        <div class="mx-auto flex min-h-24 max-w-6xl flex-wrap items-center justify-between gap-4 px-5 py-4 sm:px-8">
            <a href="{{ route('home') }}" aria-label="Allimedia, úvodní stránka" class="block shrink-0">
                <x-brand-logo />
            </a>
            <nav aria-label="Hlavní navigace" class="flex flex-wrap items-center gap-5 text-sm font-medium">
                @auth
                    <a href="{{ route('admin.dashboard') }}" class="py-2 underline-offset-4 hover:underline">Administrace</a>
                    <a href="{{ route('admin.leads') }}" class="py-2 underline-offset-4 hover:underline">Kontakty</a>
                    <a href="{{ route('admin.ai.settings') }}" class="py-2 underline-offset-4 hover:underline">AI integrace</a>
                    <a href="{{ route('admin.security') }}" class="py-2" title="Zabezpečení účtu" aria-label="Zabezpečení účtu"><i data-lucide="settings" class="icon" aria-hidden="true"></i></a>
                    <form method="post" action="{{ route('logout') }}">@csrf<button type="submit" class="p-2" title="Odhlásit se" aria-label="Odhlásit se"><i data-lucide="log-out" class="icon" aria-hidden="true"></i></button></form>
                @else
                    <span class="hidden text-zinc-600 sm:inline">Web Audit</span>
                    <a href="{{ route('login') }}" class="inline-flex min-h-11 items-center gap-2 underline-offset-4 hover:underline"><i data-lucide="lock-keyhole" class="size-4" aria-hidden="true"></i>Administrace</a>
                @endauth
            </nav>
        </div>
    </header>
    <main id="content" class="flex-1">{{ $slot }}</main>
    <footer class="mt-16 border-t border-zinc-200">
        <div class="mx-auto flex max-w-6xl flex-wrap justify-between gap-3 px-5 py-7 text-sm text-zinc-600 sm:px-8">
            <span>Allimedia Web Audit</span>
            <a href="{{ route('privacy') }}" class="underline underline-offset-4">Soukromí a správa osobních údajů</a>
        </div>
    </footer>
    @livewireScripts
</body>
</html>
