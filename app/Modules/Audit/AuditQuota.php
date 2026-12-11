<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Crawling\CrawlFailure;
use Illuminate\Support\Facades\Redis;
use Illuminate\Redis\Connections\PhpRedisConnection;

final class AuditQuota
{
    private function redis(): PhpRedisConnection
    {
        $connection = Redis::connection();
        assert($connection instanceof PhpRedisConnection);
        return $connection;
    }

    private function prefix(): string
    {
        return config('audit_pipeline.quota_prefix', 'auditq:{pipeline}:');
    }

    public function admit(string $id, string $domain): void
    {
        $prefix = $this->prefix();
        $key = hash_hmac('sha256', $domain, config('app.key'));
        $script = <<<'LUA'
local now = tonumber(redis.call('TIME')[1])
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now)
if redis.call('EXISTS', KEYS[2]) == 1 then return -1 end
if redis.call('ZCARD', KEYS[1]) >= tonumber(ARGV[2]) then return -2 end
if tonumber(redis.call('GET', KEYS[3]) or '0') >= tonumber(ARGV[3]) then return -3 end
local expiry = now + tonumber(ARGV[4])
redis.call('ZADD', KEYS[1], expiry, ARGV[1])
redis.call('SET', KEYS[2], ARGV[1], 'EX', ARGV[4])
if redis.call('INCR', KEYS[3]) == 1 then redis.call('EXPIRE', KEYS[3], 3600) end
redis.call('HSET', KEYS[4], 'requests', 0, 'bytes', 0, 'deadline', now + tonumber(ARGV[5]))
redis.call('EXPIRE', KEYS[4], ARGV[4])
return 1
LUA;
        $result = $this->redis()->eval(
            $script,
            4,
            $prefix.'active',
            $prefix.'domain:'.$key,
            $prefix.'hour:'.$key,
            $prefix.$id,
            $id,
            config('audit_pipeline.max_concurrent'),
            config('audit_pipeline.domain_hour'),
            config('audit_pipeline.max_seconds') + 90,
            config('audit_pipeline.max_seconds')
        );
        if ((int) $result !== 1) {
            throw new CrawlFailure(match ((int) $result) {
                -1 => 'duplicate_audit', -2 => 'concurrency_limit', default => 'domain_quota'
            });
        }
    }

    /** @return array{active: int, domain_active: bool, domain_hour: int} */
    public function snapshot(string $domain): array
    {
        $key = hash_hmac('sha256', $domain, config('app.key'));
        $values = $this->redis()->eval(
            "local now = tonumber(redis.call('TIME')[1]); return {redis.call('ZCOUNT', KEYS[1], now, '+inf'), redis.call('EXISTS', KEYS[2]), tonumber(redis.call('GET', KEYS[3]) or '0')}",
            3,
            $this->prefix().'active',
            $this->prefix().'domain:'.$key,
            $this->prefix().'hour:'.$key
        );
        return ['active' => (int) $values[0], 'domain_active' => (bool) $values[1], 'domain_hour' => (int) $values[2]];
    }

    /** @return array{requests: int, bytes: int} */
    public function reserve(Audit $audit, string $host, string $ip, int $bytes): array
    {
        if ($host !== $audit->host) {
            throw new CrawlFailure('invalid_quota_request');
        }
        return $this->reserveHost($audit, $host, $ip, $bytes);
    }

    /** @param list<string> $externalHosts
     * @return array{requests: int, bytes: int}
     */
    public function reserveBrowser(Audit $audit, \App\Modules\Security\NormalizedUrl $url, string $type, string $ip, int $bytes, array $externalHosts): array
    {
        $policy = new \App\Modules\Crawling\BrowserResourcePolicy($audit->host, $externalHosts);
        if ($type === 'robots') {
            $policy->assertRobots($url);
        } else {
            $policy->assertAllowed($url, $type);
        }
        return $this->reserveHost($audit, $url->host, $ip, $bytes);
    }

    /** @return array{requests: int, bytes: int} */
    private function reserveHost(Audit $audit, string $host, string $ip, int $bytes): array
    {
        (new \App\Modules\Crawling\Network\PublicIpPolicy())->assertAllowed($ip);
        if ($bytes < 1024 || $bytes > 2129920) {
            throw new CrawlFailure('invalid_quota_request');
        }
        $ip = inet_ntop(inet_pton($ip));
        $prefix = $this->prefix();
        $hostKey = hash_hmac('sha256', $host, config('app.key'));
        $ipKey = hash_hmac('sha256', $ip, config('app.key'));
        $script = <<<'LUA'
local now = tonumber(redis.call('TIME')[1])
if not redis.call('ZSCORE', KEYS[1], ARGV[1]) then return {-1, 0} end
local deadline = tonumber(redis.call('HGET', KEYS[2], 'deadline') or '0')
if deadline <= now then return {-1, 0} end
local requests = tonumber(redis.call('HGET', KEYS[2], 'requests') or '0')
local bytes = tonumber(redis.call('HGET', KEYS[2], 'bytes') or '0')
if requests >= tonumber(ARGV[2]) or bytes + tonumber(ARGV[3]) > tonumber(ARGV[4]) then return {-2, 0} end
if tonumber(redis.call('GET', KEYS[3]) or '0') >= tonumber(ARGV[5]) or tonumber(redis.call('GET', KEYS[4]) or '0') >= tonumber(ARGV[6]) then return {-3, 0} end
if redis.call('INCR', KEYS[3]) == 1 then redis.call('EXPIRE', KEYS[3], 60) end
if redis.call('INCR', KEYS[4]) == 1 then redis.call('EXPIRE', KEYS[4], 60) end
redis.call('HINCRBY', KEYS[2], 'requests', 1)
redis.call('HINCRBY', KEYS[2], 'bytes', ARGV[3])
return {requests + 1, bytes + tonumber(ARGV[3])}
LUA;
        $result = $this->redis()->eval(
            $script,
            4,
            $prefix.'active',
            $prefix.$audit->id,
            $prefix.'host:'.$hostKey,
            $prefix.'server:'.$ipKey,
            $audit->id,
            config('audit_pipeline.max_requests'),
            $bytes,
            config('audit_pipeline.max_bytes'),
            config('audit_pipeline.host_minute'),
            config('audit_pipeline.server_minute')
        );
        if ((int) $result[0] < 0) {
            throw new CrawlFailure(match ((int) $result[0]) {
                -1 => 'audit_timeout', -2 => 'audit_budget', default => 'target_quota'
            });
        }
        return ['requests' => (int) $result[0], 'bytes' => (int) $result[1]];
    }

    public function release(Audit $audit): void
    {
        if ($audit->registered_domain === null) {
            return;
        }
        $prefix = $this->prefix();
        $domain = hash_hmac('sha256', $audit->registered_domain, config('app.key'));
        $this->redis()->eval(
            "redis.call('ZREM', KEYS[1], ARGV[1]); if redis.call('GET', KEYS[2]) == ARGV[1] then redis.call('DEL', KEYS[2]) end; redis.call('DEL', KEYS[3]); return 1",
            3,
            $prefix.'active',
            $prefix.'domain:'.$domain,
            $prefix.$audit->id,
            $audit->id
        );
    }
}
