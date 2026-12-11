<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Audit\Audit;
use App\Modules\Reports\AI\AuditExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AiExportController
{
    public function show(Audit $audit, AuditExport $export): \Illuminate\Contracts\View\View
    {
        return view('admin.ai-export', ['audit' => $audit, 'available' => $export->available($audit), 'parts' => []]);
    }

    public function prepare(Audit $audit, Request $request, AuditExport $export): \Illuminate\Contracts\View\View|\Illuminate\Http\Response
    {
        $input = $request->validate(['packages' => ['required', 'array', 'min:1', 'max:3'], 'packages.*' => ['required', 'distinct', Rule::in($export->available($audit))],
            'template' => ['required', Rule::in(array_keys(config('ai_prompts.templates')))], 'format' => ['required', Rule::in(['markdown', 'json', 'copy', 'zip'])],
            'part' => ['nullable', 'integer', 'min:1', 'max:200'], 'export_kind' => ['sometimes', Rule::in(['client', 'technical', 'priorities', 'manifest'])]]);
        $kind = $input['export_kind'] ?? 'technical';
        if ($input['format'] === 'zip') {
            abort_unless($kind === 'technical', 422, 'ZIP je určený pro kompletní technický export.');
            return response(
                app(\App\Modules\Reports\AI\TechnicalBundle::class)->bytes($audit, $input['packages'], $input['template']),
                200,
                ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="allimedia-technical.zip"', 'Cache-Control' => 'private, no-store']
            );
        }
        if (in_array($kind, ['client', 'priorities'], true)) {
            $client = app(\App\Modules\Reports\AI\ClientExport::class);
            $data = $client->data($audit, $input['packages'], $kind === 'priorities');
            $body = $input['format'] === 'json' ? json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) : $client->markdown($data);
            if ($input['format'] === 'copy') {
                return view('admin.ai-export', ['audit' => $audit, 'available' => $export->available($audit), 'parts' => [$body]]);
            }
            return response($body, 200, ['Content-Type' => $input['format'] === 'json' ? 'application/json; charset=utf-8' : 'text/markdown; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="allimedia-'.$kind.'.'.($input['format'] === 'json' ? 'json' : 'md').'"', 'Cache-Control' => 'private, no-store']);
        }
        $parts = $export->parts($audit, $input['packages'], $input['template']);
        if ($kind === 'manifest') {
            return response(
                json_encode($export->manifest($parts), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                200,
                ['Content-Type' => 'application/json; charset=utf-8', 'Content-Disposition' => 'attachment; filename="allimedia-manifest.json"', 'Cache-Control' => 'private, no-store']
            );
        }
        DB::table('admin_audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'ai.export.prepared', 'correlation_id' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now()]);
        if ($input['format'] === 'copy') {
            return view('admin.ai-export', ['audit' => $audit, 'available' => $export->available($audit), 'parts' => array_map($export->markdown(...), $parts)]);
        }
        $index = ($input['part'] ?? 1) - 1;
        abort_unless(isset($parts[$index]), 422);
        $json = $input['format'] === 'json';
        $body = $json ? json_encode($parts[$index], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) : $export->markdown($parts[$index]);
        return response($body, 200, ['Content-Type' => $json ? 'application/json; charset=utf-8' : 'text/markdown; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="allimedia-audit-part-'.($index + 1).'.'.($json ? 'json' : 'md').'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Export-Parts' => (string) count($parts)]);
    }
}
