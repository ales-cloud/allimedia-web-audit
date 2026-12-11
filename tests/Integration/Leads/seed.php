<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Integrations\Leads\IntegrationIdentity;
use App\Modules\Leads\Lead;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test'
    || config('database.redis.options.prefix') !== 'allimedia_phase9_tests_') {
    throw new RuntimeException('Driver vyžaduje izolované testovací prostředí.');
}
$file = base_path('.artifacts/leads-test/credentials.json');
$mode = $argv[1] ?? 'setup';
if ($mode === 'setup') {
    \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
    app(\App\Modules\Integrations\Leads\ErasureLedger::class)->initialize();
    $owner = User::factory()->create(['role' => 'owner']);
    $secret = bin2hex(random_bytes(32));
    $identity = IntegrationIdentity::create(['user_id' => $owner->id, 'name' => 'phase9-local-only', 'secret' => $secret, 'expires_at' => now()->addHour()]);
    $lead = Lead::create(['email' => 'pilot@example.test', 'email_hash' => hash('sha256', (string) Str::uuid()), 'domain' => 'example.test',
        'categories' => ['seo', 'aeo'], 'verified_at' => now(), 'marketing_consent' => true, 'consent_version' => 'fixture.1',
        'consented_at' => now(), 'retention_until' => now()->addDays(30)]);
    file_put_contents($file, json_encode(['identity' => $identity->id, 'secret' => $secret, 'owner' => $owner->id, 'lead' => $lead->id], JSON_THROW_ON_ERROR));
    chmod($file, 0644);
    echo "Lokální fixture připravená.\n";
} else {
    $data = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    if ($mode === 'revoke-consent') {
        Lead::whereKey($data['lead'])->update(['marketing_consent' => false]);
    } elseif ($mode === 'restore-consent') {
        Lead::whereKey($data['lead'])->update(['marketing_consent' => true, 'consented_at' => now()]);
    } elseif ($mode === 'verify-erased') {
        if (Lead::whereKey($data['lead'])->exists()) {
            throw new RuntimeException('WordPress výmaz se nepropsal do Laravelu.');
        }
        echo "Výmaz obou systémů potvrzen.\n";
    } elseif ($mode === 'rotate-generation') {
        $generation = (string) Str::uuid();
        DB::transaction(function () use ($generation): void {
            $state = DB::table('lead_sync_state')->where('id', 1)->lockForUpdate()->first();
            DB::table('lead_sync_state')->where('id', 1)->update(['generation' => $generation]);
            app(\App\Modules\Integrations\Leads\ErasureLedger::class)->checkpoint((int) $state->revision, $generation);
        });
        echo "Generace lokální fixture změněna.\n";
    } elseif ($mode === 'recover') {
        config(['leads_integration.enabled' => false]);
        if (\Illuminate\Support\Facades\Artisan::call('app:leads-recover', ['--confirm' => true]) !== 0) {
            throw new RuntimeException('Obnova fixture neprošla.');
        }
        $identity = IntegrationIdentity::findOrFail($data['identity']);
        if ($identity->revoked_at === null || Lead::whereKey($data['lead'])->exists()) {
            throw new RuntimeException('Stará identita nebo vymazaný kontakt přežily obnovu.');
        }
        // Nová testovací identita; žádné produkční tajemství ani skutečný endpoint.
        $replacement = IntegrationIdentity::create(['user_id' => $data['owner'], 'name' => 'phase10-recovery-fixture',
            'secret' => bin2hex(random_bytes(32)), 'expires_at' => now()->addHour()]);
        $data['previous_identity'] = $data['identity'];
        $data['identity'] = $replacement->id;
        $data['secret'] = $replacement->secret;
        file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
        echo "Obnova se zachovaným registrem výmazů a novou identitou potvrzena.\n";
    } elseif ($mode === 'cleanup') {
        DB::table('lead_sync_state')->where('id', 1)->update(['ledger_id' => null]);
        $ledgerPath = (string) config('leads_integration.ledger_path');
        if (is_file($ledgerPath)) {
            unlink($ledgerPath);
        }
        DB::table('lead_sync_events')->where('id', $data['lead'])->delete();
        Lead::whereKey($data['lead'])->delete();
        IntegrationIdentity::whereKey($data['identity'])->delete();
        User::whereKey($data['owner'])->delete();
        unlink($file);
    } else {
        throw new RuntimeException('Neplatný režim driveru.');
    }
}
