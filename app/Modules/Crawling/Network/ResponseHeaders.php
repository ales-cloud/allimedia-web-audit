<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Network;

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\FetchLimits;

final class ResponseHeaders
{
    /** @var array<string, list<string>> */
    public array $values = [];
    public int $bytes = 0;
    public int $status = 0;
    private bool $complete = false;

    public function __construct(private FetchLimits $limits, private bool $head = false)
    {
    }

    public function accept(string $line): void
    {
        $this->bytes += strlen($line);
        if ($this->bytes > $this->limits->maxHeaderBytes) {
            throw new CrawlFailure('headers_too_large');
        }
        if (!str_ends_with($line, "\r\n")) {
            throw new CrawlFailure('invalid_headers');
        }
        $line = substr($line, 0, -2);
        if (preg_match('~^HTTP/1\.[01] ([1-5][0-9]{2})(?: [^\x00-\x1f\x7f]*)?$~D', $line, $match)) {
            if ($this->status >= 200) {
                throw new CrawlFailure('invalid_headers');
            }
            $this->status = (int) $match[1];
            $this->values = [];
            $this->complete = false;
            return;
        }
        if ($line === '') {
            $this->validate();
            $this->complete = true;
            return;
        }
        if ($this->complete || $this->status === 0 || !preg_match("/^([!#$%&'*+.^_`|~0-9A-Za-z-]+):[ \t]*([^\x00-\x08\x0a-\x1f\x7f]*)$/D", $line, $match)) {
            throw new CrawlFailure('invalid_headers');
        }
        $name = strtolower($match[1]);
        $this->values[$name][] = trim($match[2]);
    }

    private function validate(): void
    {
        foreach (['location', 'content-type', 'content-length', 'content-encoding', 'transfer-encoding'] as $key) {
            if (count($this->values[$key] ?? []) > 1) {
                throw new CrawlFailure('invalid_headers');
            }
        }
        if (isset($this->values['content-length'], $this->values['transfer-encoding'])) {
            throw new CrawlFailure('invalid_headers');
        }
        if (isset($this->values['content-length'])) {
            $length = $this->values['content-length'][0];
            if (!ctype_digit($length) || strlen($length) > 10) {
                throw new CrawlFailure('invalid_headers');
            }
            if (!$this->head && (int) $length > $this->limits->maxBodyBytes) {
                throw new CrawlFailure('response_too_large');
            }
        }
        if (strtolower($this->values['content-encoding'][0] ?? 'identity') !== 'identity') {
            throw new CrawlFailure('unsupported_encoding');
        }
    }
}
