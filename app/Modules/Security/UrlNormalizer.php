<?php

declare(strict_types=1);

namespace App\Modules\Security;

use InvalidArgumentException;
use League\Uri\Uri;
use Throwable;

final class UrlNormalizer
{
    public function normalize(string $input): NormalizedUrl
    {
        if (strlen($input) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/u', $input) !== 0) {
            throw new InvalidArgumentException('Adresa obsahuje nepovolené znaky nebo je příliš dlouhá.');
        }

        if (!preg_match('~^https?://([^/?#]+)~i', $input, $authority) || str_contains($authority[1], '%')) {
            throw new InvalidArgumentException('Zadejte úplnou HTTP nebo HTTPS adresu bez kódovaného hostitele.');
        }

        try {
            $uri = Uri::new($input);
            $scheme = strtolower($uri->getScheme() ?? '');
            $host = strtolower($uri->getHost() ?? '');
            $port = $uri->getPort();
            if ($uri->getUserInfo() !== null || str_contains($authority[1], '@')) {
                throw new InvalidArgumentException('Adresa nesmí obsahovat přihlašovací údaje.');
            }
            if (!in_array($scheme, ['http', 'https'], true) || ($port !== null && $port !== ($scheme === 'https' ? 443 : 80))) {
                throw new InvalidArgumentException('Povoleny jsou pouze standardní porty HTTP a HTTPS.');
            }
            // Jedna koncová DNS tečka je ekvivalentní stejnému hostiteli bez tečky.
            $host = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
            $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false || strlen($ascii) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $ascii)) {
                throw new InvalidArgumentException('Zadejte platný veřejný název domény, nikoli IP adresu.');
            }
            $uri = $uri->withScheme($scheme)->withHost($ascii)->withPort(null)->withFragment(null);
            if (($uri->getPath()) === '') {
                $uri = $uri->withPath('/');
            }

            return new NormalizedUrl((string) $uri, $ascii);
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new InvalidArgumentException('Adresu se nepodařilo bezpečně zpracovat.');
        }
    }
}
