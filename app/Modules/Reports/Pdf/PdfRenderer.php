<?php

declare(strict_types=1);

namespace App\Modules\Reports\Pdf;

interface PdfRenderer
{
    /** @return array{bytes: string, tool_version: string, methodology: string} */
    public function render(string $html, string $id, string $fence, \Closure $guard): array;
}
