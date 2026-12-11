<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Leads;

use App\Modules\Leads\Lead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LeadsApiController
{
    public function snapshot(Request $request, LeadJournal $journal): JsonResponse
    {
        $input = $request->validate(['after' => ['sometimes', 'uuid'], 'generation' => ['sometimes', 'required_with:revision', 'uuid'], 'revision' => ['sometimes', 'required_with:generation', 'integer', 'min:0']]);
        $journal->refresh();
        return DB::transaction(function () use ($input, $request): JsonResponse {
            $state = DB::table('lead_sync_state')->where('id', 1)->lockForUpdate()->first();
            abort_if(isset($input['generation']) && ($input['generation'] !== $state->generation || (int) $input['revision'] !== (int) $state->revision), 409);
            abort_if(isset($input['after']) && !isset($input['generation']), 422);
            $all = DB::table('lead_sync_events')->where('type', 'lead.snapshot')->orderBy('id')->get(['id', 'revision']);
            $digest = hash('sha256', $all->map(fn ($row): string => $row->id.':'.$row->revision)->implode("\n"));
            $query = DB::table('lead_sync_events')->where('type', 'lead.snapshot')->orderBy('id');
            if (isset($input['after'])) {
                $query->where('id', '>', $input['after']);
            }
            $rows = $query->limit((int) config('leads_integration.page_size') + 1)->get();
            $events = $rows->take(config('leads_integration.page_size'))->map(fn ($row): array => ['id' => $row->id, 'revision' => (int) $row->revision, 'type' => 'lead.snapshot', 'data' => json_decode(Crypt::decryptString($row->payload), true, flags: JSON_THROW_ON_ERROR)])->values()->all();
            $payload = ['schema' => '1.1.0', 'kind' => 'snapshot', 'generation' => $state->generation, 'cursor' => (int) $state->revision,
                'digest' => $digest, 'total' => $all->count(), 'after' => $events === [] ? null : $events[array_key_last($events)]['id'],
                'has_more' => $rows->count() > config('leads_integration.page_size'), 'obtained_at' => now()->toIso8601String(), 'events' => $events];
            abort_if(strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > config('leads_integration.max_response_bytes'), 413);
            $this->log($request, 'leads.integration.snapshot');
            return response()->json($payload);
        });
    }

    public function changes(Request $request, LeadJournal $journal): JsonResponse
    {
        $input = $request->validate(['after' => ['sometimes', 'integer', 'min:0'], 'generation' => ['sometimes', 'uuid']]);
        $journal->refresh();
        return DB::transaction(function () use ($input, $request): JsonResponse {
            $state = DB::table('lead_sync_state')->where('id', 1)->lockForUpdate()->first();
            abort_if(isset($input['generation']) && $input['generation'] !== $state->generation, 410);
            $after = (int) ($input['after'] ?? 0);
            abort_if($after > $state->revision, 410);
            $rows = DB::table('lead_sync_events')->whereNotNull('revision')->where('revision', '>', $after)->orderBy('revision')
                ->limit((int) config('leads_integration.page_size') + 1)->get();
            $more = $rows->count() > config('leads_integration.page_size');
            $events = [];
            foreach ($rows->take(config('leads_integration.page_size')) as $row) {
                $events[] = ['id' => $row->id, 'revision' => (int) $row->revision, 'type' => $row->type,
                    'data' => $row->type === 'lead.snapshot' ? json_decode(Crypt::decryptString($row->payload), true, flags: JSON_THROW_ON_ERROR) : null];
            }
            $cursor = $events === [] ? $after : $events[array_key_last($events)]['revision'];
            $payload = ['schema' => '1.0.0', 'generation' => $state->generation, 'cursor' => $cursor,
                'has_more' => $more, 'obtained_at' => now()->toIso8601String(), 'events' => $events];
            abort_if(strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > config('leads_integration.max_response_bytes'), 413);
            $this->log($request, 'leads.integration.read');
            return response()->json($payload);
        });
    }

    public function erase(Request $request, LeadJournal $journal): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        DB::transaction(function () use ($data, $journal): void {
            $known = DB::table('lead_sync_events')->where('id', $data['id'])->exists();
            $lead = Lead::find($data['id']);
            // Opakovaný potvrzený výmaz zůstává idempotentní i po retenci SQL tombstonu.
            abort_if(!$known && $lead !== null, 404);
            if ($lead !== null) {
                $ids = Lead::where('email_hash', $lead->email_hash)->pluck('id')->all();
                $journal->forget($ids);
                Lead::whereIn('id', $ids)->delete();
            }
        }, 3);
        $this->log($request, 'leads.integration.erased');
        return response()->json(['erased' => true]);
    }

    private function log(Request $request, string $action): void
    {
        $identity = $request->attributes->get('lead_identity');
        DB::table('admin_audit_logs')->insert(['user_id' => $identity->user_id, 'action' => $action,
            'correlation_id' => (string) Str::uuid(), 'created_at' => now()]);
    }
}
