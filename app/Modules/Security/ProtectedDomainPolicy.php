<?php

declare(strict_types=1);

namespace App\Modules\Security;

use InvalidArgumentException;

final class ProtectedDomainPolicy
{
    /** @param list<string>|null $domains */
    public function __construct(private ?array $domains = null)
    {
    }

    public function assertPublicAllowed(NormalizedUrl $url): void
    {
        // Povinná doména se nedá odstranit chybou v konfiguraci.
        $protected = array_unique(['allimedia.cz', ...($this->domains ?? config('audit.protected_domains', []))]);
        foreach ($protected as $domain) {
            $domain = (new UrlNormalizer())->normalize('https://'.trim($domain))->host;
            if ($url->host === $domain || str_ends_with($url->host, '.'.$domain)) {
                throw new InvalidArgumentException('Veřejný audit této domény není povolen.');
            }
        }
    }
}
