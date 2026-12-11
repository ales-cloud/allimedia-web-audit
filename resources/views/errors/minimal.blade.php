<!DOCTYPE html>
<html lang="cs">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title>@yield('title') | Allimedia Web Audit</title><x-favicons />@vite(['resources/css/app.css'])</head>
<body class="mx-auto max-w-xl px-6 py-16"><a href="/" aria-label="Allimedia, úvodní stránka"><x-brand-logo /></a><p class="mt-4 font-display text-xl font-bold">Allimedia Web Audit</p><main class="mt-12"><p class="text-sm text-zinc-600">@yield('code')</p><h1 class="mt-3 font-display text-2xl font-bold">@yield('title')</h1><p class="mt-4 leading-relaxed text-zinc-600">@yield('message')</p><a href="/" class="button mt-8">Zpět na úvod</a></main></body>
</html>
