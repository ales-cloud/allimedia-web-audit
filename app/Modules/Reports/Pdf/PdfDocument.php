<?php

declare(strict_types=1);

namespace App\Modules\Reports\Pdf;

use App\Modules\Audit\Audit;
use App\Modules\Browser\BrowserReport;
use App\Modules\Reports\ReportDataBuilder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\File;

final class PdfDocument
{
    /** @param list<string> $packages */
    public function html(Audit $audit, array $packages, string $variant = 'client'): string
    {
        abort_unless(in_array($variant, ['client', 'technical'], true), 422);
        $selected = clone $audit;
        $selected->categories = $packages;
        $report = app(ReportDataBuilder::class)->full($selected);
        abort_if($report->checks->count() > config('pdf_reports.max_checks'), 422, 'PDF překračuje bezpečný rozsah. Zvolte menší kombinaci oblastí.');
        $fonts = [];
        foreach (['Inter' => 'inter', 'Plus Jakarta Sans' => 'plus-jakarta-sans'] as $family => $prefix) {
            foreach (['latin-400', 'latin-ext-400', 'latin-600', 'latin-ext-600', 'latin-700', 'latin-ext-700'] as $subset) {
                $files = glob(public_path('build/assets/'.$prefix.'-'.$subset.'-normal-*.woff2'));
                if (count($files) !== 1 || is_link($files[0]) || filesize($files[0]) > 120000) {
                    throw new \RuntimeException('Lokální PDF font není bezpečně dostupný.');
                }
                $fonts[] = ['family' => $family, 'weight' => substr($subset, -3), 'data' => base64_encode(File::get($files[0])), 'range' => str_starts_with($subset, 'latin-ext') ? 'U+0100-024F,U+1E00-1EFF' : 'U+0000-00FF,U+2000-206F'];
            }
        }
        $screenshots = [];
        $bytes = 0;
        if (in_array('technical', $packages, true)) {
            $assets = collect(app(BrowserReport::class)->assets($audit))->whereIn('type', ['screenshot', 'preview_screenshot'])
                ->sortBy(static fn (array $asset): int => $asset['type'] === 'preview_screenshot' ? 0 : 1)->unique('viewport');
            foreach ($assets as $asset) {
                $row = \Illuminate\Support\Facades\DB::table('audit_assets')->where('id', $asset['id'])->where('audit_id', $audit->id)->first();
                if ($row === null || !preg_match('~^audits/'.preg_quote($audit->id, '~').'/[a-zA-Z0-9._-]+\.png$~D', $row->private_key)
                    || $row->mime !== 'image/png' || $row->size > 1048576 || !Storage::disk('local')->exists($row->private_key) || $bytes + $row->size > 1048576) {
                    continue;
                }
                $path = Storage::disk('local')->path($row->private_key);
                $root = realpath(Storage::disk('local')->path(''));
                if (is_link($path) || realpath(dirname($path)) !== $root.'/audits/'.$audit->id) {
                    continue;
                }
                $image = Storage::disk('local')->get($row->private_key);
                if (strlen($image) !== (int) $row->size || !str_starts_with($image, "\x89PNG\r\n\x1a\n")) {
                    continue;
                }
                $bytes += strlen($image);
                $screenshots[] = $asset + ['embedded' => base64_encode($image)];
            }
        }
        $css = File::get(resource_path('css/app.css'));
        $colors = [];
        foreach (['brand', 'brand-dark'] as $token) {
            if (!preg_match('/--color-'.preg_quote($token, '/').':\s*(#[a-f0-9]{6})\s*;/i', $css, $match)) {
                throw new \RuntimeException('Brandový token není dostupný.');
            }
            $colors[$token] = $match[1];
        }
        $manual = \App\Modules\Manual\ManualRequest::where('audit_id', $audit->id)->first();
        $review = \App\Modules\Reports\ReportReview::where('audit_id', $audit->id)->first();
        $approved = $review !== null ? app(\App\Modules\Reports\ReportReviews::class)->approved($audit, $review)
            : ($manual?->reviewed_at !== null && hash_equals((string) $manual->review_hash, app(\App\Modules\Manual\ManualQuality::class)->hash($audit)));
        $quality = app(\App\Modules\Reports\ReportQuality::class)->build($selected, $report);
        $html = view('reports.pdf', ['manual' => $manual, 'variant' => $variant, 'review' => $review,
            'approved' => $approved,
            'snapshot' => app(\App\Modules\Reports\ReportSnapshot::class)->hash($audit), 'quality' => $quality,
            'report' => $report, 'packages' => $packages, 'scores' => array_intersect_key($report->scores, array_flip($packages)), 'colors' => $colors,
            'fonts' => $fonts, 'screenshots' => $screenshots, 'browserSessions' => in_array('technical', $packages, true) ? app(BrowserReport::class)->sessions($audit) : []])->render();
        abort_if(strlen($html) > config('pdf_reports.max_html_bytes'), 422, 'PDF překračuje bezpečný objem podkladů.');
        return $html;
    }
}
