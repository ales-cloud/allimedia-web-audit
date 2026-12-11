<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ProtectedDomainTest extends TestCase
{
    #[DataProvider('protectedUrls')]
    public function test_blokuje_chranenou_domenu_po_normalizaci(string $input): void
    {
        $url = app(UrlNormalizer::class)->normalize($input);
        $this->expectException(InvalidArgumentException::class);
        app(ProtectedDomainPolicy::class)->assertPublicAllowed($url);
    }

    public static function protectedUrls(): array
    {
        return array_map(fn (string $url): array => [$url], [
            'https://allimedia.cz', 'http://ALLIMEDIA.CZ.', 'https://www.allimedia.cz',
            'https://a.b.allimedia.cz', 'https://ａｌｌｉｍｅｄｉａ.cz', 'https://allimedia。cz',
        ]);
    }

    public function test_neblokuje_podobne_cizi_domeny(): void
    {
        foreach (['https://notallimedia.cz', 'https://allimedia.cz.example.test'] as $input) {
            app(ProtectedDomainPolicy::class)->assertPublicAllowed(app(UrlNormalizer::class)->normalize($input));
        }
        $this->assertTrue(true);
    }

    public function test_povinnou_domenu_nelze_vypnout_konfiguraci(): void
    {
        config(['audit.protected_domains' => []]);
        $this->expectException(InvalidArgumentException::class);
        app(ProtectedDomainPolicy::class)->assertPublicAllowed(app(UrlNormalizer::class)->normalize('https://allimedia.cz'));
    }

    public function test_konfigurace_idn_velka_pismena_a_koncova_tecka(): void
    {
        config(['audit.protected_domains' => ['ŽLUŤOUČKÝ.CZ.']]);
        $this->expectException(InvalidArgumentException::class);
        app(ProtectedDomainPolicy::class)->assertPublicAllowed(app(UrlNormalizer::class)->normalize('https://www.xn--luouk-uva7itb2h.cz/'));
    }
}
