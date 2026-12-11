<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Security\UrlNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlNormalizerTest extends TestCase
{
    #[DataProvider('validUrls')]
    public function test_normalizuje_platne_url(string $input, string $expected, string $host): void
    {
        $url = (new UrlNormalizer())->normalize($input);
        self::assertSame($expected, $url->value);
        self::assertSame($host, $url->host);
    }

    public static function validUrls(): array
    {
        return [
            ['HTTPS://EXAMPLE.COM:443', 'https://example.com/', 'example.com'],
            ['http://Example.com.:80/a?x=1#fragment', 'http://example.com/a?x=1', 'example.com'],
            ['https://háčky.cz/', 'https://xn--hky-ela4t.cz/', 'xn--hky-ela4t.cz'],
            ['https://example.com/a%20b', 'https://example.com/a%20b', 'example.com'],
            ['https://allimedia。cz', 'https://allimedia.cz/', 'allimedia.cz'],
        ];
    }

    #[DataProvider('invalidUrls')]
    public function test_odmita_nejednoznacne_nebo_nepovolene_url(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new UrlNormalizer())->normalize($input);
    }

    public static function invalidUrls(): array
    {
        return array_map(fn (string $url): array => [$url], [
            '', 'example.com', '//example.com', 'file:///etc/passwd', 'ftp://example.com',
            'https://user:secret@example.com', 'https://@example.com',
            'https://example.com:8080', 'http://example.com:443', 'https://example.com:80',
            'http://localhost', 'http://127.0.0.1', 'http://10.0.0.1', 'http://169.254.169.254',
            'http://[::1]', 'http://[::ffff:127.0.0.1]', 'http://[fe80::1]',
            'http://2130706433', 'http://0177.0.0.1', 'http://0x7f000001', 'http://127.1',
            'https://%61llimedia.cz', 'https://allimedia%2ecz', 'https://example.com\\@allimedia.cz',
            'https://example.com..', 'https://-example.com', "https://example.com\n", "https://exa\0mple.com",
            'https://example.com/a b', 'https://exa_mple.com', "https://example.com\t/",
        ]);
    }
}
