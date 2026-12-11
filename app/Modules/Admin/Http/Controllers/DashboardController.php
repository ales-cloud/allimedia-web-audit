<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Audit\Audit;
use Illuminate\Contracts\View\View;

final class DashboardController
{
    public function __invoke(): View
    {
        return view('admin.dashboard', ['audits' => Audit::where('user_id', auth()->id())->latest()->limit(10)->get(), 'labels' => \App\Modules\Reports\ReportVocabulary::STATES]);
    }
}
