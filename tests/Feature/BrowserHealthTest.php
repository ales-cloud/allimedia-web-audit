<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BrowserHealthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.redis.cache.database' => 15, 'cache.prefix' => 'test-browser-health:'.Str::uuid().':']);
    }

    protected function tearDown(): void
    {
        Cache::store('redis')->forget('browser:queue-heartbeat');
        parent::tearDown();
    }

    public function test_cerstvy_retezec_z_redis_je_zdravy(): void
    {
        Cache::store('redis')->put('browser:queue-heartbeat', (string) time(), 90);
        $this->artisan('app:browser-health')->assertSuccessful();
    }

    public function test_cerstve_cele_cislo_je_zdrave(): void
    {
        Cache::store('redis')->put('browser:queue-heartbeat', time(), 90);
        $this->artisan('app:browser-health')->assertSuccessful();
    }

    public function test_chybejici_heartbeat_neni_zdravy(): void
    {
        $this->artisan('app:browser-health')->assertFailed();
    }

    #[DataProvider('invalidValues')]
    public function test_neplatny_heartbeat_neni_zdravy(mixed $value): void
    {
        Cache::store('redis')->put('browser:queue-heartbeat', $value, 90);
        $this->artisan('app:browser-health')->assertFailed();
    }

    /** @return array<string, array{mixed}> */
    public static function invalidValues(): array
    {
        return ['text' => ['neplatny'], 'prazdny' => [''], 'null' => [null], 'pole' => [[]], 'boolean' => [true], 'desetinne' => [1.5]];
    }

    #[DataProvider('invalidOffsets')]
    public function test_stary_nebo_budouci_heartbeat_neni_zdravy(int $offset): void
    {
        Cache::store('redis')->put('browser:queue-heartbeat', (string) (time() + $offset), 90);
        $this->artisan('app:browser-health')->assertFailed();
    }

    /** @return array<string, array{int}> */
    public static function invalidOffsets(): array
    {
        return ['stary' => [-180], 'budouci' => [3600]];
    }
}
