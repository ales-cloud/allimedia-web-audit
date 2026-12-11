<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use App\Modules\Admin\Http\Controllers\DashboardController;
use App\Modules\Crawling\Http\FetchController;
use App\Modules\Audit\Http\AuditController;
use App\Modules\Reports\Http\ReportController;
use App\Modules\Reports\Http\ReportAudience;
use App\Modules\Reports\Http\AuthorizeAudit;
use App\Modules\Audit\Http\HomeController;
use App\Modules\Audit\Http\PublicAuditController;
use App\Modules\Leads\Http\VerificationController;
use App\Modules\Leads\Http\PrivacyController;

Route::get('/', HomeController::class)->name('home');
Route::get('/report/{token}', ReportController::class)->middleware(ReportAudience::class)->name('report.show');
Route::get('/report/{token}/status', [ReportController::class, 'status'])->middleware([ReportAudience::class, 'throttle:report-status'])->name('report.status');
Route::post('/report/{token}/email', [VerificationController::class, 'request'])->middleware([ReportAudience::class, 'throttle:report-email'])->name('report.email');
Route::post('/report/{token}/lock', [VerificationController::class, 'forget'])->middleware(ReportAudience::class)->name('report.lock');
Route::get('/overeni/{token}', [VerificationController::class, 'show'])->middleware('throttle:verification-view')->name('report.verify');
Route::post('/overeni/{token}', [VerificationController::class, 'confirm'])->middleware('throttle:verification-confirm');
Route::view('/soukromi', 'public.privacy')->name('privacy');
Route::post('/soukromi/vymaz', [PrivacyController::class, 'request'])->middleware('throttle:privacy-request')->name('privacy.request');
Route::get('/soukromi/vymaz/{token}', [PrivacyController::class, 'show'])->middleware('throttle:privacy-view')->name('privacy.confirm');
Route::post('/soukromi/vymaz/{token}', [PrivacyController::class, 'confirm'])->middleware('throttle:privacy-confirm');
Route::post('/vyvoj/ukazkovy-audit', [PublicAuditController::class, 'fixture'])->middleware('throttle:fixture')->name('audits.fixture');

// Veřejné spouštění není zapojené ani při zapnutí interního crawleru.
Route::post('/audits', [PublicAuditController::class, 'store'])
    ->middleware('throttle:submission')->name('audits.store');

Route::middleware(['auth', 'owner'])->prefix('admin')->name('admin.')->group(function (): void {
    Route::middleware(['owner.mfa', 'throttle:20,1'])->prefix('manual')->name('manual.')->controller(\App\Modules\Manual\ManualController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/sources', 'pair')->name('pair');
        Route::post('/import', 'import')->name('import');
        Route::get('/requests/{item}', 'show')->name('show');
        Route::post('/requests/{item}/approve', 'approve')->name('approve');
        Route::post('/requests/{item}/reject', 'reject')->name('reject');
        Route::post('/requests/{item}/start', 'start')->name('start');
        Route::post('/requests/{item}/review', 'review')->name('review');
        Route::post('/requests/{item}/manifest', 'manifest')->name('manifest');
        Route::post('/requests/{item}/summary', 'summary')->name('summary');
    });
    Route::view('/security', 'admin.security')->middleware('password.confirm')->name('security');
    Route::get('/', DashboardController::class)->middleware('owner.mfa')->name('dashboard');
    Route::get('/operations', \App\Modules\Admin\Http\Controllers\OperationsController::class)->middleware('owner.mfa')->name('operations');
    Route::get('/browser', [\App\Modules\Admin\Http\Controllers\BrowserTaskController::class, 'index'])->middleware('owner.mfa')->name('browser.index');
    Route::post('/browser/{task}/cancel', [\App\Modules\Admin\Http\Controllers\BrowserTaskController::class, 'cancel'])->middleware(['owner.mfa', 'throttle:10,1'])->name('browser.cancel');
    Route::get('/reports/{audit}', [ReportController::class, 'admin'])->middleware('owner.mfa')->middleware(AuthorizeAudit::class . ':fixture')->name('reports.show');
    Route::get('/reports/{audit}/review', [\App\Modules\Reports\Http\ReportReviewController::class, 'show'])->middleware('owner.mfa')->middleware(AuthorizeAudit::class . ':active')->name('reports.review');
    Route::post('/reports/{audit}/review', [\App\Modules\Reports\Http\ReportReviewController::class, 'store'])->middleware(['owner.mfa', 'throttle:30,1'])->middleware(AuthorizeAudit::class . ':active')->name('reports.review.store');
    Route::get('/audits/{audit}/pdf', [\App\Modules\Reports\Pdf\PdfController::class, 'show'])->middleware('owner.mfa')->middleware(AuthorizeAudit::class . ':active')->name('pdf.show');
    Route::post('/audits/{audit}/pdf', [\App\Modules\Reports\Pdf\PdfController::class, 'store'])->middleware(['owner.mfa', 'throttle:5,1'])->middleware(AuthorizeAudit::class . ':active')->name('pdf.store');
    Route::get('/audits/{audit}/pdf/{pdf}', [\App\Modules\Reports\Pdf\PdfController::class, 'download'])->middleware(['owner.mfa', 'signed'])->middleware(AuthorizeAudit::class . ':active')->name('pdf.download');
    Route::get('/audits/{audit}/screenshots/{asset}', \App\Modules\Browser\Http\BrowserAssetController::class)->middleware('owner.mfa')->middleware(AuthorizeAudit::class . ':active')->name('browser.asset');
    Route::get('/leads', \App\Modules\Admin\Http\Controllers\LeadController::class)->middleware('owner.mfa')->name('leads');
    Route::get('/leads-integration', [\App\Modules\Integrations\Leads\IdentityController::class, 'index'])->middleware('owner.mfa')->name('leads-integration');
    Route::post('/leads-integration', [\App\Modules\Integrations\Leads\IdentityController::class, 'create'])->middleware(['owner.mfa', 'throttle:5,1'])->name('leads-integration.create');
    Route::post('/leads-integration/{identity}/revoke', [\App\Modules\Integrations\Leads\IdentityController::class, 'revoke'])->middleware('owner.mfa')->name('leads-integration.revoke');
    Route::get('/ai', [\App\Modules\Admin\Http\Controllers\AiSettingsController::class, 'show'])->middleware('owner.mfa')->name('ai.settings');
    Route::post('/ai', [\App\Modules\Admin\Http\Controllers\AiSettingsController::class, 'update'])->middleware(['owner.mfa', 'throttle:5,1'])->name('ai.settings.update');
    Route::get('/audits/{audit}/ai-export', [\App\Modules\Admin\Http\Controllers\AiExportController::class, 'show'])->middleware('owner.mfa')->middleware(AuthorizeAudit::class . ':fixture,active')->name('ai.export');
    Route::post('/audits/{audit}/ai-export', [\App\Modules\Admin\Http\Controllers\AiExportController::class, 'prepare'])->middleware(['owner.mfa', 'throttle:10,1'])->middleware(AuthorizeAudit::class . ':fixture,active')->name('ai.export.prepare');
    Route::post('/crawler/fetch', FetchController::class)->middleware('owner.mfa')->name('crawler.fetch');
    Route::view('/audits/create', 'admin.create-audit')->middleware('owner.mfa')->name('audits.create');
    Route::post('/audits', [AuditController::class, 'store'])->middleware(['owner.mfa', 'throttle:5,1'])->name('audits.store');
    Route::post('/audits/{audit}/cancel', [AuditController::class, 'cancel'])->middleware('owner.mfa')->middleware(AuthorizeAudit::class)->name('audits.cancel');
});
