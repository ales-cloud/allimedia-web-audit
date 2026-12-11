<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CrawlerRedisLockTest extends TestCase
{
    public function test_skutecny_redis_nepusti_druhy_zamek_a_cizi_vlastnik_jej_neuvolni(): void
    {
        config(['database.redis.cache.database' => 15, 'cache.prefix' => 'test-crawler:'.Str::uuid().':']);
        $store = Cache::store('redis');
        $first = $store->lock('crawler:global', 30);
        $second = $store->lock('crawler:global', 30);
        try {
            $this->assertTrue($first->get());
            $this->assertFalse($second->get());
            $this->assertFalse($second->release());
            $this->assertTrue($first->release());
            $this->assertTrue($second->get());
        } finally {
            $first->release();
            $second->release();
        }
    }
}
