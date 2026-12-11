<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use App\Models\User;
use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;

final class SignedTransfer
{
    public function pair(User $owner, string $id, string $name, string $key): ManualSource
    {
        $id = strtolower($id);
        abort_unless($owner->role === 'owner' && $owner->two_factor_secret !== null && $owner->two_factor_confirmed_at !== null, 403);
        $decoded = base64_decode($key, true);
        abort_unless(Str::isUuid($id) && is_string($decoded) && strlen($decoded) === 32 && !ManualSource::whereKey($id)->exists(), 422, 'Neplatný nebo již spárovaný zdroj.');
        $source = new ManualSource(['id' => $id, 'user_id' => $owner->id, 'name' => $name, 'public_key' => $key, 'guard' => (string) Str::uuid()]);
        DB::transaction(function () use ($source): void {
            app(ManualRegistry::class)->pair($source);
            $source->save();
        });
        return $source;
    }

    /** @return array<string, mixed> */
    public function verify(ManualSource $source, string $json): array
    {
        abort_if(strlen($json) > config('manual.max_file_bytes'), 413);
        try {
            $envelope = json_decode($json, true, 14, JSON_THROW_ON_ERROR);
            $key = base64_decode($source->public_key, true);
            abort_unless(is_array($envelope) && count($envelope) === 3 && is_string($envelope['payload'] ?? null) && is_string($envelope['key_id'] ?? null) && is_string($envelope['signature'] ?? null), 422);
            $signature = base64_decode($envelope['signature'], true);
            abort_unless(is_string($signature) && strlen($signature) === 64 && hash_equals(hash('sha256', $key), $envelope['key_id']) && sodium_crypto_sign_verify_detached($signature, $envelope['payload'], $key), 422, 'Podpis nebyl potvrzený.');
            $data = json_decode($envelope['payload'], true, 12, JSON_THROW_ON_ERROR);
            abort_unless(is_array($data), 422);
            Validator::make($data, [
                'schema' => ['required', 'in:allimedia.manual.requests.1'], 'source_id' => ['required', 'uuid', 'in:'.$source->id],
                'created_at' => ['required', 'date'], 'expires_at' => ['required', 'date'],
                'requests' => ['present', 'array', 'max:20'], 'requests.*' => ['required', 'array:id,domain,packages,created_at,verified_at,retention_until'],
                'requests.*.id' => ['required', 'uuid', 'distinct'], 'requests.*.domain' => ['required', 'string', 'max:253'],
                'requests.*.packages' => ['required', 'array', 'min:1', 'max:3'], 'requests.*.packages.*' => ['required', 'string', 'in:technical,seo,aeo'],
                'requests.*.created_at' => ['required', 'date'], 'requests.*.verified_at' => ['required', 'date'], 'requests.*.retention_until' => ['required', 'date'],
                'erased' => ['present', 'array', 'max:500'], 'erased.*' => ['required', 'uuid', 'distinct'],
            ])->validate();
            abort_unless(count($data) === 6 && array_diff(array_keys($data), ['schema', 'source_id', 'created_at', 'expires_at', 'requests', 'erased']) === [] && array_is_list($data['requests']) && array_is_list($data['erased']), 422);
            $created = CarbonImmutable::parse($data['created_at']);
            $expires = CarbonImmutable::parse($data['expires_at']);
            abort_unless($created->betweenIncluded(now()->subDay(), now()->addMinutes(2)) && $expires->isFuture() && $expires->lessThanOrEqualTo($created->addDay()), 422, 'Podklady jsou expirované nebo mají neplatné datum.');
            foreach ($data['requests'] as $row) {
                abort_unless($row['id'] === strtolower($row['id']), 422, 'Identifikátory musí mít kanonický zápis.');
                $url = app(UrlNormalizer::class)->normalize('https://'.$row['domain'].'/');
                app(UrlSafetyPolicy::class)->assertAllowed($url, $url->host);
                abort_unless($url->host === $row['domain'] && $url->host !== 'allimedia.cz' && !str_ends_with($url->host, '.allimedia.cz') && array_is_list($row['packages']) && count(array_unique($row['packages'])) === count($row['packages']), 422);
                $submitted = CarbonImmutable::parse($row['created_at']);
                $verified = CarbonImmutable::parse($row['verified_at']);
                $retention = CarbonImmutable::parse($row['retention_until']);
                abort_unless($submitted->lessThanOrEqualTo($verified) && $verified->lessThanOrEqualTo($created->addMinutes(2)) && $retention->isFuture() && $retention->lessThanOrEqualTo($created->addDays(14)), 422);
            }
            foreach ($data['erased'] as $id) {
                abort_unless($id === strtolower($id), 422, 'Identifikátory výmazů musí mít kanonický zápis.');
            }
            return $data;
        } catch (\JsonException|\InvalidArgumentException) {
            abort(422, 'Neplatná struktura podepsaného souboru.');
        }
    }

    public function import(ManualSource $source, string $json, bool $confirmErasures): int
    {
        $data = $this->verify($source, $json);
        $registry = app(ManualRegistry::class);
        abort_unless($registry->fresh($source), 503, 'Registr výmazů vyžaduje obnovu.');
        abort_if($data['erased'] !== [] && !$confirmErasures, 422, 'Potvrďte provedení přiložených výmazů.');
        $registry->erase($source, $data['erased']);
        $source->refresh();
        return DB::transaction(function () use ($source, $data, $registry): int {
            $source = ManualSource::whereKey($source->id)->lockForUpdate()->firstOrFail();
            abort_unless($registry->fresh($source), 503);
            $deleted = $registry->read()[$source->id]['deleted'];
            $count = 0;
            foreach ($data['requests'] as $row) {
                if (isset($deleted[$row['id']])) {
                    continue;
                }
                $existing = ManualRequest::where('source_id', $source->id)->where('request_id', $row['id'])->first();
                if ($existing !== null) {
                    abort_unless($existing->domain === $row['domain'] && $existing->packages === $row['packages'] && $existing->verified_at->equalTo(CarbonImmutable::parse($row['verified_at'])) && $existing->submitted_at->equalTo(CarbonImmutable::parse($row['created_at'])), 409, 'Podklady odporují dřívějšímu importu.');
                    continue;
                }
                $item = ManualRequest::create(['source_id' => $source->id, 'request_id' => $row['id'], 'domain' => $row['domain'], 'packages' => $row['packages'], 'submitted_at' => $row['created_at'], 'verified_at' => $row['verified_at'], 'retention_until' => $row['retention_until']]);
                app(ManualApproval::class)->event($item, 'imported');
                app(ManualApproval::class)->event($item, 'awaiting_approval');
                $count++;
            }
            abort_unless($registry->fresh($source), 503);
            return $count;
        });
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{payload: string, key_id: string, signature: string}
     */
    public function sign(array $payload): array
    {
        $pair = $this->keypair();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return ['payload' => $json, 'key_id' => hash('sha256', sodium_crypto_sign_publickey($pair)), 'signature' => base64_encode(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair)))];
    }

    public function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey($this->keypair()));
    }

    private function keypair(): string
    {
        $key = (string) config('app.key');
        abort_unless($key !== '', 503);
        return sodium_crypto_sign_seed_keypair(hash_hmac('sha256', 'allimedia.manual.manifest.1', $key, true));
    }
}
