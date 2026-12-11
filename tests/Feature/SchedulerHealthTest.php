<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SchedulerHealthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.redis.cache.database' => 15,
            'cache.prefix' => 'test-scheduler:'.Str::uuid().':',
        ]);
    }

    public function test_cerstvy_cas_jako_retezec_z_redis_je_zdravy(): void
    {
        $store = Cache::store('redis');
        try {
            $store->put('scheduler:heartbeat', (string) time(), 60);
            $this->artisan('app:scheduler-health')->assertSuccessful();
        } finally {
            $store->forget('scheduler:heartbeat');
        }
    }

    public function test_stary_heartbeat_neni_zdravy(): void
    {
        $store = Cache::store('redis');
        try {
            $store->put('scheduler:heartbeat', (string) (time() - 180), 60);
            $this->artisan('app:scheduler-health')->assertFailed();
        } finally {
            $store->forget('scheduler:heartbeat');
        }
    }
}
