<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Horizon\Horizon;
use Livewire\Livewire;
use App\Modules\Audit\AuditSetup;
use App\Modules\Crawling\Contracts\PageFetcher;
use App\Modules\Crawling\IsolatedPageFetcher;
use App\Modules\Crawling\Runtime\UnixRpcClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Modules\Reports\RuleInterpretation::class);
        $this->app->bind(\App\Modules\Reports\Pdf\PdfRenderer::class, \App\Modules\Browser\IsolatedPdfRenderer::class);
        $this->app->bind(\App\Modules\Integrations\PageSpeed\PageSpeedProvider::class, \App\Modules\Integrations\PageSpeed\DisabledPageSpeedProvider::class);
        $this->app->bind(\App\Modules\Integrations\AI\AiProvider::class, \App\Modules\Integrations\AI\DisabledOpenAiProvider::class);
        $this->app->bind(PageFetcher::class, fn (): PageFetcher => new IsolatedPageFetcher(
            new UnixRpcClient(config('crawler.socket'), (int) config('crawler.job_timeout_seconds') + 10),
            (bool) config('crawler.enabled'),
        ));
    }

    public function boot(): void
    {
        Event::listen(\Illuminate\Queue\Events\Looping::class, function (): void {
            if (config('browser_audit.queue_worker')) {
                \Illuminate\Support\Facades\Cache::store('redis')->put('browser:queue-heartbeat', time(), 90);
            }
            if (config('pdf_reports.queue_worker')) {
                \Illuminate\Support\Facades\Cache::store('redis')->put('pdf:queue-heartbeat', time(), 90);
            }
        });
        foreach (['fixture' => 5, 'submission' => 10, 'report-status' => 60, 'report-email' => 10, 'verification-view' => 30, 'verification-confirm' => 10, 'privacy-request' => 10, 'privacy-view' => 30, 'privacy-confirm' => 10] as $purpose => $maximum) {
            \Illuminate\Support\Facades\RateLimiter::for($purpose, static fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute($maximum)
                ->by($purpose.'|'.\App\Modules\Leads\EmailIdentity::hash((string) $request->ip())));
        }
        Livewire::component('audit-setup', AuditSetup::class);
        Horizon::auth(fn ($request): bool => $request->user() instanceof User && $request->user()->role === 'owner');

        foreach ([TwoFactorAuthenticationConfirmed::class, ValidTwoFactorAuthenticationCodeProvided::class] as $event) {
            Event::listen($event, function ($event): void {
                request()->session()->put('admin.mfa_verified', true);
                request()->session()->put('admin.mfa_identity', hash('sha256', $event->user->id.'|'.$event->user->two_factor_secret));
            });
        }
        foreach ([Login::class => 'login', Logout::class => 'logout'] as $event => $action) {
            Event::listen($event, function ($event) use ($action): void {
                if ($action === 'logout') {
                    request()->session()->forget(['admin.mfa_verified', 'admin.mfa_identity']);
                }
                DB::table('admin_audit_logs')->insert([
                    'user_id' => $event->user?->getAuthIdentifier(),
                    'correlation_id' => (string) Str::uuid(),
                    'action' => $action,
                    'created_at' => now(),
                ]);
            });
        }
        // Cílové weby smí načítat jen izolovaný transport, nikdy běžný HTTP klient.
        Http::preventStrayRequests();
    }
}
