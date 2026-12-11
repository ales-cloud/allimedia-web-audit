<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Leads;

use App\Modules\Leads\Lead;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LeadJournal
{
    public function refresh(): void
    {
        $ledger = app(ErasureLedger::class);
        DB::transaction(function () use ($ledger): void {
            $state = DB::table('lead_sync_state')->where('id', 1)->lockForUpdate()->first();
            $registry = $ledger->required() ? $ledger->read() : null;
            if ($registry !== null) {
                abort_unless($state->ledger_id === $registry['id'] && (int) $state->revision === $registry['head'] && $state->generation === $registry['generation'], 503);
                foreach ($registry['erased'] as $id => $entry) {
                    if ($entry['action'] === 'delete') {
                        Lead::where(function ($q) use ($id, $entry): void {
                            $q->where('id', $id);
                            if ($entry['hash'] !== null) {
                                $q->orWhere(fn ($same) => $same->where('email_hash', $entry['hash'])->where('created_at', '<=', $entry['at']));
                            }
                        })->delete();
                    } else {
                        Lead::whereKey($id)->where('consented_at', '<=', $entry['at'])->update(['marketing_consent' => false]);
                    }
                }
            }
            $query = Lead::whereNotNull('verified_at')->where('marketing_consent', true)->where('retention_until', '>', now())
                ->whereNotNull('consent_version')->whereNotNull('consented_at')->whereNotNull('domain')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('suppression_list')->whereColumn('suppression_list.email_hash', 'leads.email_hash'));
            abort_if((clone $query)->count() > config('leads_integration.max_contacts'), 503);
            $leads = $query->orderBy('id')->get();
            foreach ($leads as $lead) {
                $data = app(LeadProjection::class)->forLead($lead);
                $json = json_encode($data, JSON_THROW_ON_ERROR);
                $hash = hash('sha256', $json);
                /** @var \stdClass|null $row */
                $row = DB::table('lead_sync_events')->where('id', $lead->id)->first();
                if ($row?->source_hash === $hash && $row->type === 'lead.snapshot') {
                    continue;
                }
                $revision = ++$state->revision;
                DB::table('lead_sync_events')->updateOrInsert(['id' => $lead->id], ['lead_id' => $lead->id, 'type' => 'lead.snapshot',
                    'payload' => Crypt::encryptString($json), 'source_hash' => $hash, 'revision' => $revision, 'updated_at' => now(), 'created_at' => $row->created_at ?? now()]);
            }
            foreach (DB::table('lead_sync_events')->where('type', 'lead.snapshot')->whereNotIn('id', $leads->modelKeys())->pluck('id') as $id) {
                $lead = Lead::find($id);
                $ledger->record([['id' => $id, 'hash' => $lead?->email_hash, 'action' => $lead !== null && $lead->retention_until->isFuture() ? 'revoke' : 'delete']]);
                $this->tombstone($id, ++$state->revision);
            }
            $old = DB::table('lead_sync_events')->where('type', 'lead.deleted')->where('updated_at', '<', now()->subDays(config('leads_integration.tombstone_days')));
            if ($old->exists()) {
                $old->delete();
                $state->generation = (string) Str::uuid();
            }
            // Nové write-ahead záznamy zůstanou uzavřené do následujícího úplného průchodu.
            $currentRegistry = $ledger->required() ? $ledger->read() : null;
            DB::table('lead_sync_state')->where('id', 1)->update(['revision' => $state->revision, 'generation' => $state->generation,
                'ledger_guard' => $registry !== null && $currentRegistry['guard'] === $registry['guard'] ? $registry['guard'] : $state->ledger_guard]);
            $ledger->checkpoint((int) $state->revision, $state->generation, $currentRegistry['guard'] ?? null);
        }, 3);
    }

    /** @param list<string> $ids */
    public function forget(array $ids): void
    {
        app(ErasureLedger::class)->record(Lead::whereIn('id', $ids)->get()->map(fn (Lead $lead): array => ['id' => $lead->id, 'hash' => $lead->email_hash, 'action' => 'delete'])->all());
        DB::transaction(function () use ($ids): void {
            $state = DB::table('lead_sync_state')->where('id', 1)->lockForUpdate()->first();
            $ledger = app(ErasureLedger::class);
            if ($ledger->required()) {
                $registry = $ledger->read();
                abort_unless($state->ledger_id === $registry['id'] && (int) $state->revision === $registry['head'] && $state->generation === $registry['generation'], 503);
            }
            DB::table('lead_sync_events')->whereIn('lead_id', $ids)->whereNull('revision')->delete();
            foreach (DB::table('lead_sync_events')->whereIn('id', $ids)->where('type', 'lead.snapshot')->pluck('id') as $id) {
                $this->tombstone($id, ++$state->revision);
            }
            DB::table('lead_sync_state')->where('id', 1)->update(['revision' => $state->revision]);
            app(ErasureLedger::class)->checkpoint((int) $state->revision, $state->generation);
        }, 3);
    }

    private function tombstone(string $id, int $revision): void
    {
        DB::table('lead_sync_events')->where('id', $id)->update(['lead_id' => null, 'type' => 'lead.deleted', 'payload' => '{}',
            'source_hash' => null, 'revision' => $revision, 'updated_at' => now()]);
    }
}
