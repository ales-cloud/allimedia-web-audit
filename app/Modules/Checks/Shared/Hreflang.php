<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;
use League\Uri\BaseUri;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Languages;
use Symfony\Component\Intl\Scripts;

final class Hreflang
{
    /** @param list<array<string, mixed>> $alternates
     * @return array<string, int>
     */
    public function metrics(array $alternates): array
    {
        $f = ['hreflang_invalid' => 0, 'hreflang_duplicates' => 0, 'hreflang_conflicts' => 0, 'x_default' => 0];
        $languages = [];
        foreach ($alternates as $a) {
            $f['hreflang_invalid'] += !$a['valid_code'] || !$a['valid_url'] || !($a['absolute_url'] ?? false) ? 1 : 0;
            $f['x_default'] += $a['language'] === 'x-default' ? 1 : 0;
            if (isset($languages[$a['language']])) {
                $f['hreflang_duplicates']++;
                $f['hreflang_conflicts'] += $languages[$a['language']] !== $a['target'] ? 1 : 0;
            }
            $languages[$a['language']] = $a['target'];
        }
        return $f;
    }

    public function valid(string $code): bool
    {
        if (strtolower($code) === 'x-default') {
            return true;
        }
        if (!preg_match('/^([a-z]{2})(?:-([a-z]{4}))?(?:-([a-z]{2}))?$/iD', $code, $parts)) {
            return false;
        }
        return Languages::exists(strtolower($parts[1]))
            && (empty($parts[2]) || Scripts::exists(ucfirst(strtolower($parts[2]))))
            && (empty($parts[3]) || Countries::exists(strtoupper($parts[3])));
    }

    /** @return array<string, mixed> */
    public function reference(string $code, string $href, string $base): array
    {
        $result = ['language' => $this->valid($code) ? strtolower($code) : 'invalid', 'valid_code' => $this->valid($code), 'valid_url' => false, 'absolute_url' => (bool) preg_match('~^https?://~i', $href), 'target' => null, 'url' => null];
        try {
            if (trim($href) === '') {
                return $result;
            }
            $url = (new UrlNormalizer())->normalize((string) BaseUri::from($base)->resolve($href));
            $result['target'] = hash('sha256', $url->value);
            $result['valid_url'] = true;
            try {
                (new UrlSafetyPolicy())->assertAllowed($url, (new UrlNormalizer())->normalize($base)->host);
                $result['url'] = $url->value;
            } catch (\Throwable) {
                // Vztah mimo scope evidujeme jen hashem, nikdy jej nestahujeme.
            }
        } catch (\Throwable) {
        }
        return $result;
    }
}
