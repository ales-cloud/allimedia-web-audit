<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Network;

use App\Modules\Crawling\CrawlFailure;
use Symfony\Component\HttpFoundation\IpUtils;

final class PublicIpPolicy
{
    // Konzervativní nadmnožina zvláštních rozsahů IANA; některé veřejné výjimky záměrně nepovolujeme.
    public const IPV4_DENY = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3', '168.63.129.16/32',
    ];

    public const IPV6_DENY = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    public function assertAllowed(string $ip): void
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (!IpUtils::checkIp($ip, self::IPV4_DENY)) {
                return;
            }
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            if (IpUtils::checkIp($ip, '2000::/3') && !IpUtils::checkIp($ip, self::IPV6_DENY)) {
                return;
            }
        }
        throw new CrawlFailure('blocked_ip');
    }
}
