<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class OperationsThresholdTest extends TestCase
{
    use RefreshDatabase;

    public function test_upozorneni_vyzaduje_tri_po_sobe_jdouci_zavady_a_po_oprave_zanikne(): void
    {
        // Vlastní paměťový adaptér izoluje test od živých provozních upozornění.
        config(['cache.stores.redis.driver' => 'array', 'production.minimum_disk_bytes' => PHP_INT_MAX]);
        Cache::purge('redis');
        for ($sample = 1; $sample <= 3; $sample++) {
            Artisan::call('app:operations-check');
            $this->assertSame($sample, Cache::store('redis')->get('operations:previous-issues')['disk_capacity']);
            $this->assertSame($sample === 3, in_array('disk_capacity', Cache::store('redis')->get('operations:alerts'), true));
        }
        config(['production.minimum_disk_bytes' => 1]);
        Artisan::call('app:operations-check');
        $this->assertNotContains('disk_capacity', Cache::store('redis')->get('operations:alerts'));
        $this->assertNotNull(Cache::store('redis')->get('operations:last-check'));
    }
}
