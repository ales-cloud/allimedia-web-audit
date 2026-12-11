<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Data;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Crawling\CrawlFailure;

final readonly class FetchResult
{
    /** @param array<string, list<string>> $headers
     * @param list<array{url: string, status: int, location: string}> $redirects
     * @param array<string, int|bool> $observations
     */
    public function __construct(
        public string $originalUrl,
        public string $finalUrl,
        public ?int $httpStatus = null,
        public array $headers = [],
        public array $redirects = [],
        public ?string $contentType = null,
        public ?string $charset = null,
        public int $transferredBytes = 0,
        public float $durationMs = 0,
        public string $html = '',
        public ?string $errorCode = null,
        public array $observations = [],
    ) {
    }

    public function toSnapshot(): PageSnapshot
    {
        if ($this->errorCode !== null || $this->httpStatus === null) {
            throw new CrawlFailure($this->errorCode ?? 'missing_response');
        }
        return new PageSnapshot($this->finalUrl, $this->httpStatus, $this->headers, $this->html, $this->redirects, network: $this->observations);
    }

    /** @return array<string, mixed> */
    public function toWire(): array
    {
        $data = get_object_vars($this);
        unset($data['html']);
        $data['body_base64'] = base64_encode($this->html);
        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function fromWire(array $data): self
    {
        foreach (['originalUrl', 'finalUrl', 'body_base64'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                throw new CrawlFailure('invalid_worker_response');
            }
        }
        foreach (['contentType', 'charset', 'errorCode'] as $key) {
            if (!array_key_exists($key, $data) || ($data[$key] !== null && !is_string($data[$key]))) {
                throw new CrawlFailure('invalid_worker_response');
            }
        }
        if ($data['errorCode'] !== null && !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $data['errorCode'])) {
            throw new CrawlFailure('invalid_worker_response');
        }
        if (!array_key_exists('httpStatus', $data) || ($data['httpStatus'] !== null && (!is_int($data['httpStatus']) || $data['httpStatus'] < 200 || $data['httpStatus'] > 599))
            || !is_array($data['headers'] ?? null) || count($data['headers']) > 256
            || !is_array($data['redirects'] ?? null) || !array_is_list($data['redirects']) || count($data['redirects']) > 11
            || !is_int($data['transferredBytes'] ?? null) || $data['transferredBytes'] < 0
            || !is_numeric($data['durationMs'] ?? null) || !is_finite((float) $data['durationMs']) || $data['durationMs'] < 0) {
            throw new CrawlFailure('invalid_worker_response');
        }
        foreach ($data['headers'] as $name => $values) {
            if (!is_string($name) || strtolower($name) === 'set-cookie' || !is_array($values) || !array_is_list($values)) {
                throw new CrawlFailure('invalid_worker_response');
            }
            foreach ($values as $value) {
                if (!is_string($value)) {
                    throw new CrawlFailure('invalid_worker_response');
                }
            }
        }
        foreach ($data['redirects'] as $redirect) {
            if (!is_array($redirect) || !is_string($redirect['url'] ?? null) || !is_string($redirect['location'] ?? null) || !is_int($redirect['status'] ?? null)) {
                throw new CrawlFailure('invalid_worker_response');
            }
        }
        $body = base64_decode($data['body_base64'], true);
        if ($body === false || strlen($body) > 8388608) {
            throw new CrawlFailure('invalid_worker_response');
        }
        return new self(
            $data['originalUrl'],
            $data['finalUrl'],
            $data['httpStatus'],
            $data['headers'],
            $data['redirects'],
            $data['contentType'],
            $data['charset'],
            $data['transferredBytes'],
            (float) $data['durationMs'],
            $body,
            $data['errorCode'],
            \App\Modules\Crawling\Network\ResponseObservations::validate($data['observations'] ?? []),
        );
    }
}
