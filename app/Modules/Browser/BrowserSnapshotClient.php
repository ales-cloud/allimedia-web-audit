<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Crawling\CrawlFailure;

final class BrowserSnapshotClient
{
    private float $lastGuardAt = 0;

    public function renderTask(\App\Modules\Audit\Audit $audit, BrowserTask $task): BrowserObservation
    {
        $input = $task->input;
        if ($input === null || !is_string($input['url'] ?? null) || !is_string($input['html'] ?? null) || !is_bool($input['live'] ?? null)
            || ($input['live'] && !config('browser_audit.live_enabled'))) {
            throw new CrawlFailure('browser_disabled');
        }
        $guard = static fn (?string $phase = null) => app(BrowserTasks::class)->guard($task->id, $task->fence, $phase);
        $broker = $input['live'] ? new BrowserResourceBroker($audit, config('browser_audit.external_resource_hosts'), $guard) : null;
        return $this->exchange($input['url'], $input['html'], config('browser_audit.default_viewports'), false, $broker, $task, $guard);
    }

    /** @param list<string> $viewports */
    public function renderLive(\App\Modules\Audit\Audit $audit, string $url, array $viewports = ['desktop', 'mobile'], bool $fullPage = false): BrowserObservation
    {
        if (!app()->environment('testing') && !config('browser_audit.live_enabled')) {
            throw new CrawlFailure('browser_live_disabled');
        }
        return $this->exchange($url, '', $viewports, $fullPage, new BrowserResourceBroker($audit, config('browser_audit.external_resource_hosts')));
    }

    /** @param list<string> $viewports */
    public function render(string $url, string $html, array $viewports = ['desktop', 'mobile'], bool $fullPage = false): BrowserObservation
    {
        return $this->exchange($url, $html, $viewports, $fullPage);
    }

    /** @param list<string> $viewports */
    private function exchange(string $url, string $html, array $viewports, bool $fullPage, ?BrowserResourceBroker $broker = null, ?BrowserTask $task = null, ?\Closure $guard = null): BrowserObservation
    {
        if (!app()->environment('testing') && !config('browser_audit.enabled')) {
            throw new CrawlFailure('browser_disabled');
        }
        $identity = $task === null ? [] : ['task_id' => $task->id, 'fence' => $task->fence];
        if ($task !== null && app()->environment('testing') && isset($task->input['test_hold'])) {
            $identity['test_hold'] = $task->input['test_hold'];
        }
        $payload = json_encode(['operation' => 'render', 'url' => $url, 'html' => $html, 'viewports' => $viewports, 'full_page' => $fullPage, 'mode' => $broker === null ? 'offline' : 'live'] + $identity, JSON_THROW_ON_ERROR)."\n";
        if (strlen($html) > config('browser_audit.max_input_bytes') || strlen($payload) > 1100000) {
            throw new CrawlFailure('browser_input_limit');
        }
        $socket = @stream_socket_client('unix://'.config('browser_audit.socket'), $errno, $error, 2);
        if ($socket === false) {
            throw new CrawlFailure('browser_unavailable');
        }
        try {
            $this->lastGuardAt = 0;
            stream_set_blocking($socket, false);
            $deadline = microtime(true) + 40;
            $buffer = '';
            $this->write($socket, $payload, $deadline, $guard);
            $rounds = $events = 0;
            do {
                $line = $this->read($socket, $buffer, $deadline, $guard);
                $message = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (is_array($message) && ($message['operation'] ?? '') === 'progress') {
                    if ($task === null || ++$events > 16 || ($message['task_id'] ?? '') !== $task->id || ($message['fence'] ?? '') !== $task->fence
                        || !in_array($message['phase'] ?? '', BrowserTask::PHASES, true)) {
                        throw new CrawlFailure('browser_invalid_response');
                    }
                    $guard($message['phase']);
                    continue;
                }
                if (!is_array($message) || ($message['operation'] ?? '') !== 'resource') {
                    break;
                }
                if ($broker === null || ++$rounds > 40 || !is_string($message['id'] ?? null) || !preg_match('/^[a-f0-9-]{36}$/D', $message['id'])) {
                    throw new CrawlFailure('browser_invalid_response');
                }
                $reply = json_encode(['operation' => 'resource_result', 'id' => $message['id'], 'result' => $broker->fetch($message)], JSON_THROW_ON_ERROR)."\n";
                $this->write($socket, $reply, $deadline, $guard);
            } while (true);
            $data = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data) || isset($data['error'])) {
                throw new CrawlFailure(in_array($data['error'] ?? '', ['browser_busy', 'browser_timeout', 'browser_cancelled', 'sandbox_unavailable', 'browser_input_failed', 'browser_navigation_failed', 'browser_measurement_failed', 'browser_accessibility_failed', 'browser_screenshot_failed'], true) ? $data['error'] : 'browser_failed');
            }
            if (($data['source'] ?? null) !== ($broker === null ? 'chromium_snapshot' : 'chromium_live')) {
                throw new CrawlFailure('browser_invalid_response');
            }
            return BrowserObservation::fromWire($data);
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket */
    private function write($socket, string $payload, float $deadline, ?\Closure $guard): void
    {
        $offset = 0;
        while ($offset < strlen($payload)) {
            $this->check($deadline, $guard);
            $read = $except = [];
            $write = [$socket];
            if (@stream_select($read, $write, $except, 0, 200000) !== 1) {
                continue;
            }
            $written = @fwrite($socket, substr($payload, $offset));
            if ($written === false || $written === 0) {
                throw new CrawlFailure('browser_unavailable');
            }
            $offset += $written;
        }
    }

    /** @param resource $socket */
    private function read($socket, string &$buffer, float $deadline, ?\Closure $guard): string
    {
        while (!str_contains($buffer, "\n")) {
            $this->check($deadline, $guard);
            $read = [$socket];
            $write = $except = [];
            if (@stream_select($read, $write, $except, 0, 200000) !== 1) {
                continue;
            }
            $chunk = @fread($socket, 65536);
            if ($chunk === false || ($chunk === '' && feof($socket))) {
                throw new CrawlFailure('browser_unavailable');
            }
            $buffer .= $chunk;
            if (strlen($buffer) > 6500000) {
                throw new CrawlFailure('browser_invalid_response');
            }
        }
        $end = strpos($buffer, "\n") + 1;
        $line = substr($buffer, 0, $end);
        $buffer = substr($buffer, $end);
        return $line;
    }

    private function check(float $deadline, ?\Closure $guard): void
    {
        if (microtime(true) >= $deadline) {
            throw new CrawlFailure('browser_timeout');
        }
        if ($guard !== null && microtime(true) - $this->lastGuardAt >= 0.25) {
            $this->lastGuardAt = microtime(true);
            $guard();
        }
    }
}
