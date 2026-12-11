<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http;

use App\Modules\Audit\FixtureAudit;
use App\Modules\Reports\ReportToken;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class HomeController
{
    public function __invoke(Request $request): View
    {
        $request->session()->put('audit_request_key', ReportToken::generate());
        $request->session()->put('audit_form_issued_at', time());
        return view('home', ['fixturesEnabled' => FixtureAudit::enabled()]);
    }
}
