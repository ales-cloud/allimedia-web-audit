@props(['title' => 'Report | Allimedia Web Audit'])
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }}</title>
    <x-favicons />
    @vite(['resources/css/app.css'])
</head>
<body class="report-document mx-auto max-w-4xl px-8 py-10 text-sm">
    <header class="report-header flex flex-wrap items-center justify-between gap-5 border-b-4 border-brand pb-6">
        <x-brand-logo embedded />
        <span class="font-display text-lg font-bold">Allimedia Web Audit</span>
    </header>
    <main class="py-8">{{ $slot }}</main>
    <footer class="border-t border-brand-dark pt-4 text-xs text-zinc-600">Allimedia Web Audit · Rozsah a metodická omezení jsou součástí reportu.</footer>
</body>
</html>
