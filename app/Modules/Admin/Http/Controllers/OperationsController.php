<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Operations;
use Illuminate\Http\Request;

final class OperationsController
{
    public function __invoke(Request $request, Operations $operations): \Illuminate\Contracts\View\View
    {
        return view('admin.operations', ['data' => $operations->snapshot($request->user()->id)]);
    }
}
