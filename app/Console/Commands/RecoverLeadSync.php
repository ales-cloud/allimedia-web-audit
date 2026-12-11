<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Integrations\Leads\ErasureLedger;
use App\Modules\Integrations\Leads\IntegrationIdentity;
use App\Modules\Integrations\Leads\LeadJournal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RecoverLeadSync extends Command
{
    protected $signature = 'app:leads-recover {--initialize : Pouze první vytvoření registru} {--confirm : Potvrzení aktuálního nezávislého registru výmazů}';
    protected $description = 'Obnova lineage při vypnutém integračním API, bez obnovování vymazaných kontaktů.';

    public function handle(ErasureLedger $ledger, LeadJournal $journal): int
    {
        if (config('leads_integration.enabled') || !$this->option('confirm')) {
            $this->error('Nejprve vypněte integrační API a potvrďte aktuální nezávislý registr.');
            return self::FAILURE;
        }
        if ($this->option('initialize')) {
            $ledger->initialize();
        } else {
            $current = $ledger->read();
            DB::transaction(function () use ($current, $ledger): void {
                $state = DB::table('lead_sync_state')->where('id', 1)->lockForUpdate()->first();
                $generation = (string) Str::uuid();
                $revision = max((int) $state->revision, $current['head']) + 1;
                DB::table('lead_sync_state')->where('id', 1)->update(['generation' => $generation, 'revision' => $revision, 'ledger_id' => $current['id']]);
                IntegrationIdentity::whereNull('revoked_at')->update(['revoked_at' => now()]);
                $ledger->checkpoint($revision, $generation);
            });
            $journal->refresh();
        }
        $this->info('Registr ověřený; po obnově vydat novou integrační identitu. Produkční API zůstává vypnuté.');
        return self::SUCCESS;
    }
}
