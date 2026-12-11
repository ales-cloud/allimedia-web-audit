<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Http;

use App\Models\User;
use App\Modules\Crawling\CrawlerCoordinator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FetchController
{
    public function __invoke(Request $request, CrawlerCoordinator $coordinator): JsonResponse
    {
        abort_if(config('audit_pipeline.enabled'), 503, 'V auditním režimu používejte pouze koordinovanou auditní frontu.');
        $data = $request->validate(['url' => ['required', 'string', 'max:2048']]);
        $owner = $request->user();
        abort_unless($owner instanceof User, 403);
        $result = $coordinator->fetchForOwner($owner, $data['url'], $request->ip() ?? 'unknown');

        return response()->json($result, $result['status'] === 'completed' ? 200 : 422);
    }
}
