<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('PDF_REPORTS_ENABLED', false),
    'queue_worker' => (bool) env('PDF_QUEUE_CONSUMER', false),
    'socket' => '/run/pdf/worker.sock',
    'version' => '8.4.0',
    'max_html_bytes' => 4194304,
    'max_pdf_bytes' => 4194304,
    'max_checks' => 4000,
    'max_pending' => 5,
    'deadline_seconds' => 180,
];
