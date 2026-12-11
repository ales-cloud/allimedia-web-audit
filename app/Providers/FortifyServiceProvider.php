<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

final class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Fortify::loginView(fn () => view('auth.login'));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));
        Fortify::authenticateUsing(function (Request $request): ?User {
            $request->merge(['remember' => false]);
            $user = User::where('email', strtolower($request->string('email')->toString()))->first();
            if ($user && Hash::check($request->string('password')->toString(), $user->password) && $user->role === 'owner') {
                return $user;
            }

            return null;
        });
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by(hash('sha256', (string) $request->ip())),
            Limit::perMinute(5)->by(hash('sha256', strtolower($request->string('email')->toString()).'|'.$request->ip())),
        ]);
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by((string) $request->session()->get('login.id', $request->ip())));
    }
}
