<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

use App\Models\User;
use App\Modules\Crawling\Contracts\PageFetcher;
use App\Modules\Security\UrlNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CrawlerCoordinator
{
    public function __construct(private PageFetcher $fetcher, private UrlNormalizer $normalizer)
    {
    }

    /** @return array<string, mixed> */
    public function fetchForOwner(User $owner, string $input, string $clientIp): array
    {
        abort_unless($owner->role === 'owner' && $owner->two_factor_confirmed_at !== null && $owner->two_factor_secret !== null, 403);
        abort_unless(config('crawler.enabled') && config('crawler.max_concurrent') === 1 && config('crawler.max_urls') === 1, 503, 'Interní crawler je vypnutý.');
        try {
            $url = $this->normalizer->normalize($input);
        } catch (InvalidArgumentException) {
            abort(422, 'Adresa není povolená.');
        }
        $limits = FetchLimits::fromArray(config('crawler'));
        $hostHash = hash_hmac('sha256', $url->host, config('app.key'));
        $ipHash = hash_hmac('sha256', $clientIp, config('app.key'));
        $lease = $limits->jobTimeoutSeconds + 20;
        $domainLock = Cache::lock('crawler:domain:'.$hostHash, $lease);
        abort_unless($domainLock->get(), 409, 'Tato doména se právě zpracovává.');
        $globalLock = Cache::lock('crawler:global', $lease);
        try {
            abort_unless($globalLock->get(), 429, 'Crawler je právě vytížený.');
            try {
                foreach ([
                    ['crawler:ip:'.$ipHash, (int) config('crawler.requests_per_ip_minute'), 60],
                    ['crawler:quota:'.$hostHash, (int) config('crawler.audits_per_domain_hour'), 3600],
                ] as [$key, $max, $seconds]) {
                    abort_if($max < 1 || RateLimiter::tooManyAttempts($key, $max), 429, 'Limit získávání stránek byl vyčerpán.');
                }
                RateLimiter::hit('crawler:ip:'.$ipHash, 60);
                RateLimiter::hit('crawler:quota:'.$hostHash, 3600);
                $id = (string) Str::uuid();
                DB::table('crawl_fetches')->insert([
                    'id' => $id, 'user_id' => $owner->id, 'host_hash' => $hostHash,
                    'status' => 'running', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                try {
                    $result = $this->fetcher->fetch($url, true);
                    $code = $result->errorCode;
                    $metadata = [
                        'http_status' => $result->httpStatus, 'content_type' => $result->contentType,
                        'transferred_bytes' => $result->transferredBytes, 'duration_ms' => (int) ceil($result->durationMs),
                        'redirect_count' => count($result->redirects),
                    ];
                } catch (\Throwable $exception) {
                    $code = $exception instanceof CrawlFailure ? $exception->reason : 'worker_failed';
                    $metadata = [];
                }
                $status = $code === null ? 'completed' : 'failed';
                DB::table('crawl_fetches')->where('id', $id)->update([
                    ...$metadata, 'status' => $status, 'error_code' => $code,
                    'finished_at' => now(), 'updated_at' => now(),
                ]);
                Log::log($code === null ? 'info' : 'warning', 'crawler_task', ['correlation_id' => $id, 'status' => $status, 'error_code' => $code, 'host_hash' => $hostHash]);
                return ['id' => $id, 'status' => $status, 'error_code' => $code, ...$metadata];
            } finally {
                $globalLock->release();
            }
        } finally {
            $domainLock->release();
        }
    }
}
