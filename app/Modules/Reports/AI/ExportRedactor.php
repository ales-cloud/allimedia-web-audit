<?php

declare(strict_types=1);

namespace App\Modules\Reports\AI;

final class ExportRedactor
{
    public function text(string $value): string
    {
        $value = mb_substr($value, 0, 4000);
        $value = preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $value);
        $value = preg_replace('/(?:authorization|proxy-authorization|cookie|set-cookie|api[_-]?key|(?:access[_-]?|refresh[_-]?)?token|client[_-]?secret|session|password)\s*[:=]\s*[^\r\n]+/i', '[citlivé údaje odstraněny]', $value);
        $value = preg_replace('/\bBearer\s+\S+/i', '[autorizace odstraněna]', $value);
        $value = preg_replace('~https?://[^\s<>"\x27]+~iu', '[URL odstraněna]', $value);
        $value = preg_replace('~(?:redis|postgres(?:ql)?|mysql|file|ws|wss|ldap)://[^\s<>]+~i', '[infrastruktura odstraněna]', $value);
        $value = preg_replace('/[\w.+-]+@[\w.-]+\.[\p{L}]{2,}/u', '[e-mail odstraněn]', $value);
        $value = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[IP odstraněna]', $value);
        $value = preg_replace('/\b(?:[a-f0-9]{1,4}:){2,}[a-f0-9:]*\b/i', '[IP odstraněna]', $value);
        $value = preg_replace('/(?:\+\d{1,3}[ -]?)?(?:\d[ -]?){9,}/', '[identifikátor odstraněn]', $value);
        $value = preg_replace('/\b(?:sk-[A-Za-z0-9_-]{8,}|[a-f0-9]{32,})\b/i', '[token odstraněn]', $value);
        $value = preg_replace('~(?:[A-Za-z]:[\\\\/]|/(?:home|var|etc|tmp|mnt|run)/)[^\s<>"\x27]+~u', '[lokální cesta odstraněna]', $value);
        // Zabrání uzavření datového bloku v Markdownu; význam zůstává textový.
        return str_replace('`', "'", $value);
    }

    /** @param array<string, mixed> $evidence
     * @return array<string, int|float|bool|string>
     */
    public function evidence(array $evidence): array
    {
        $safe = [];
        foreach (array_slice($evidence, 0, 60, true) as $key => $value) {
            if (in_array($key, ['cookies', 'cookie_secure_missing', 'cookie_httponly_missing', 'cookie_samesite_missing', 'cookie_samesite_invalid', 'cookie_invalid'], true)
                && is_int($value) && $value >= 0 && $value <= 1000000) {
                $safe[$key] = $value;
                continue;
            }
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) || preg_match('/cookie|auth|token|secret|email|password|(?:^|_)ip(?:_|$)|host|url|path/i', $key)) {
                continue;
            }
            if (is_int($value) || is_bool($value)) {
                $safe[$key] = $value;
            } elseif (is_float($value) && is_finite($value) && abs($value) <= 2000000000) {
                $safe[$key] = $value;
            } elseif (in_array($key, ['state', 'source', 'render_state'], true) && in_array($value, ['available', 'unavailable', 'not_checked', 'invalid', 'unreachable', 'offline', 'partial', 'complete', 'chromium_snapshot', 'chromium_live'], true)) {
                $safe[$key] = $value;
            } elseif ($key === 'reason') {
                $safe[$key] = \App\Modules\Reports\ReportVocabulary::reason(is_string($value) ? $value : null);
            }
        }
        if (in_array($evidence['source'] ?? '', ['chromium_snapshot', 'chromium_live'], true)) {
            $safe['source'] = $evidence['source'];
            foreach (array_slice(is_array($evidence['viewports'] ?? null) ? $evidence['viewports'] : [], 0, 2) as $index => $viewport) {
                if (!is_array($viewport)) {
                    continue;
                }
                $prefix = 'viewport_'.$index.'_';
                if (in_array($viewport['viewport'] ?? '', ['desktop', 'mobile', 'mobile_small', 'tablet'], true)) {
                    $safe[$prefix.'name'] = $viewport['viewport'];
                }
                foreach (['width', 'height', 'count', 'manual_review'] as $name) {
                    if (is_int($viewport[$name] ?? null) && $viewport[$name] >= 0 && $viewport[$name] <= 1000000) {
                        $safe[$prefix.$name] = $viewport[$name];
                    }
                }
                $elements = is_array($viewport['elements'] ?? null) ? $viewport['elements'] : [];
                foreach (array_slice(is_array($viewport['findings'] ?? null) ? $viewport['findings'] : [], 0, 3) as $findingIndex => $finding) {
                    if (!is_array($finding)) {
                        continue;
                    }
                    foreach (array_slice(is_array($finding['wcag'] ?? null) ? $finding['wcag'] : [], 0, 3) as $criterionIndex => $criterion) {
                        if (is_string($criterion) && preg_match('/^wcag[1-4]\d{2,3}$/D', $criterion)) {
                            $safe[$prefix.'wcag_'.$findingIndex.'_'.$criterionIndex] = $criterion;
                        }
                    }
                    $elements = [...$elements, ...(is_array($finding['elements'] ?? null) ? $finding['elements'] : [])];
                }
                foreach (array_slice($elements, 0, 3) as $elementIndex => $element) {
                    if (!is_array($element) || !is_string($element['element'] ?? null) || !preg_match('/^element-\d{1,4}$/D', $element['element'])) {
                        continue;
                    }
                    $safe[$prefix.'element_'.$elementIndex] = $element['element'];
                    foreach (['x', 'y', 'width', 'height'] as $coordinate) {
                        $value = $element[$coordinate] ?? null;
                        if ((is_int($value) || is_float($value)) && is_finite((float) $value) && abs($value) <= 1000000) {
                            $safe[$prefix.'element_'.$elementIndex.'_'.$coordinate] = $value;
                        }
                    }
                }
            }
        }
        return array_slice($safe, 0, 60, true);
    }
}
