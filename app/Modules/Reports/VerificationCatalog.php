<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use Illuminate\Support\Str;

final class VerificationCatalog
{
    private const HOSTS = ['pagespeed.web.dev', 'validator.schema.org', 'search.google.com', 'securityheaders.com', 'www.ssllabs.com', 'wave.webaim.org'];

    private const PATHS = ['pagespeed.web.dev' => '/', 'validator.schema.org' => '/', 'search.google.com' => '/test/rich-results', 'securityheaders.com' => '/', 'www.ssllabs.com' => '/ssltest/', 'wave.webaim.org' => '/'];

    public function publicTarget(string $host, string $mode): bool
    {
        if ($mode !== 'public') {
            return false;
        }
        $host = strtolower(rtrim($host, '.'));
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            try {
                (new \App\Modules\Crawling\Network\PublicIpPolicy())->assertAllowed(trim($host, '[]'));
                return true;
            } catch (\App\Modules\Crawling\CrawlFailure) {
                return false;
            }
        }
        return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host) === 1
            && !\Illuminate\Support\Str::endsWith($host, ['.test', '.localhost', '.local', '.internal', '.invalid', '.example', '.onion']);
    }

    /** @return list<array{id: string, name: string, description: string, url: ?string, instructions: string, limitations: string, prefill: bool}> */
    public function forRule(string $rule, bool $publicTarget): array
    {
        $result = [];
        foreach (config('verification_tools.tools', []) as $id => $tool) {
            if (!Str::is($tool['rules'], $rule)) {
                continue;
            }
            $url = $tool['url'];
            $parts = parse_url($url);
            $safe = is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array($parts['host'] ?? '', self::HOSTS, true)
                && ($parts['path'] ?? '/') === self::PATHS[$parts['host']]
                && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']) && !isset($parts['query']) && !isset($parts['fragment'])
                && !preg_match('/[\x00-\x20\\\\]/', $url);
            // Nepředáváme cílové URL ani tokeny. Lokální/interní audity mají pouze ruční pokyny.
            $result[] = ['id' => $id, 'name' => $tool['name'], 'description' => $tool['description'], 'url' => $safe && $publicTarget ? $url : null,
                'instructions' => $publicTarget ? $tool['instructions'] : 'Lokální ani interní adresu neposílejte externím nástrojům. Porovnejte uložené údaje ručně ve zdrojovém kódu a vývojářských nástrojích.',
                'limitations' => $tool['limitations'], 'prefill' => false];
        }
        return $result;
    }
}
