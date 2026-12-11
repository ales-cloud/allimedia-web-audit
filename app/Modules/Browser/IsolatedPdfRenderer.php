<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Reports\Pdf\PdfRenderer;

final class IsolatedPdfRenderer implements PdfRenderer
{
    public function render(string $html, string $id, string $fence, \Closure $guard): array
    {
        if (!config('pdf_reports.enabled') || strlen($html) > config('pdf_reports.max_html_bytes')) {
            throw new CrawlFailure('pdf_disabled_or_limit');
        }
        $socket = @stream_socket_client('unix://'.config('pdf_reports.socket'), $errno, $error, 2);
        if ($socket === false) {
            throw new CrawlFailure('pdf_unavailable');
        }
        try {
            stream_set_blocking($socket, false);
            $deadline = microtime(true) + 35;
            $payload = json_encode(['operation' => 'render', 'mode' => 'pdf', 'task_id' => $id, 'fence' => $fence, 'html' => $html], JSON_THROW_ON_ERROR)."\n";
            $offset = 0;
            $buffer = '';
            while (!str_contains($buffer, "\n")) {
                $guard();
                if (microtime(true) >= $deadline) {
                    throw new CrawlFailure('pdf_timeout');
                }
                $read = [$socket];
                $write = $offset < strlen($payload) ? [$socket] : [];
                $except = [];
                @stream_select($read, $write, $except, 0, 200000);
                if ($write !== []) {
                    $written = @fwrite($socket, substr($payload, $offset, 65536));
                    if ($written === false || $written === 0) {
                        throw new CrawlFailure('pdf_unavailable');
                    }
                    $offset += $written;
                }
                {
                    $chunk = @fread($socket, 65536);
                    if ($chunk === false || ($chunk === '' && feof($socket))) {
                        throw new CrawlFailure('pdf_unavailable');
                    }
                    $buffer .= $chunk;
                    if (strlen($buffer) > 6500000) {
                        throw new CrawlFailure('pdf_output_limit');
                    }
                }
            }
            $data = json_decode($buffer, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($data) || ($data['source'] ?? '') !== 'chromium_pdf' || ($data['javascript'] ?? true) !== false || ($data['network'] ?? true) !== false) {
                throw new CrawlFailure('pdf_failed');
            }
            $bytes = is_string($data['pdf'] ?? null) ? base64_decode($data['pdf'], true) : false;
            if ($bytes === false || !str_starts_with($bytes, '%PDF-') || strlen($bytes) > config('pdf_reports.max_pdf_bytes')
                || !is_string($data['tool_version'] ?? null) || !preg_match('/^\d+(?:\.\d+){1,3}$/D', $data['tool_version']) || ($data['methodology'] ?? '') !== '8.0.0') {
                throw new CrawlFailure('pdf_invalid_response');
            }
            return ['bytes' => $bytes, 'tool_version' => $data['tool_version'], 'methodology' => $data['methodology']];
        } finally {
            fclose($socket);
        }
    }
}
