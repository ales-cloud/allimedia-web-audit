<x-layout title="Zabezpečení | Allimedia Web Audit">
    <div class="mx-auto max-w-2xl px-5 pt-12 sm:px-8">
        <h1 class="font-display text-2xl font-bold">Zabezpečení účtu</h1>
        <p class="mt-4 text-zinc-600">Administrace vyžaduje ověření druhým faktorem.</p>
        <x-form-errors />
        @if(!auth()->user()->two_factor_secret)
            <form method="post" action="{{ route('two-factor.enable') }}" class="mt-8">@csrf<button type="submit" class="button">Nastavit druhý faktor<i data-lucide="shield-check" class="icon" aria-hidden="true"></i></button></form>
        @elseif(!auth()->user()->two_factor_confirmed_at)
            <div class="mt-8 max-w-full overflow-hidden [&_svg]:max-w-full">{!! auth()->user()->twoFactorQrCodeSvg() !!}</div>
            <p class="mt-5 text-sm leading-relaxed">Naskenujte QR kód ověřovací aplikací a zadejte šestimístný kód.</p>
            <form method="post" action="{{ route('two-factor.confirm') }}" class="mt-6 max-w-sm">
                @csrf
                <label for="code" class="text-sm font-semibold">Ověřovací kód</label>
                <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required class="field">
                <button type="submit" class="button mt-5">Potvrdit druhý faktor<i data-lucide="check" class="icon" aria-hidden="true"></i></button>
            </form>
        @else
            <p class="mt-8 border-l-4 border-brand bg-zinc-50 p-4 font-semibold">Druhý faktor je aktivní.</p>
            @if(session('admin.mfa_verified'))
                <details class="mt-6 border-y border-zinc-200 py-5">
                    <summary class="cursor-pointer text-sm font-semibold">Obnovovací kódy</summary>
                    <p class="mt-4 text-sm text-zinc-600">Uložte je na bezpečné místo. Každý kód lze použít jednou.</p>
                    <ul class="mt-4 grid gap-2 font-mono text-sm sm:grid-cols-2">@foreach(auth()->user()->recoveryCodes() as $code)<li>{{ $code }}</li>@endforeach</ul>
                </details>
                <a href="{{ route('admin.dashboard') }}" class="button mt-6">Otevřít administraci<i data-lucide="arrow-right" class="icon" aria-hidden="true"></i></a>
            @else
                <p class="mt-5">Pro vstup se odhlaste a znovu přihlaste s druhým faktorem.</p>
            @endif
        @endif
    </div>
</x-layout>
