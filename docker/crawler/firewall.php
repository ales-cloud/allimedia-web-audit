<?php

declare(strict_types=1);

use App\Modules\Crawling\Network\PublicIpPolicy;

require '/worker/vendor/autoload.php';
$dns = getenv('CRAWLER_DNS_IP') ?: '1.1.1.1';
(new PublicIpPolicy())->assertAllowed($dns);
if (filter_var($dns, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
    || !preg_match('/^nameserver '.preg_quote($dns, '/').'$/m', file_get_contents('/etc/resolv.conf'))
    || preg_match_all('/^nameserver /m', file_get_contents('/etc/resolv.conf')) !== 1) {
    throw new RuntimeException('Resolver neodpovídá firewallové konfiguraci.');
}
$run = static function (array $arguments): void {
    $process = proc_open($arguments, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
    if ($process === false || proc_close($process) !== 0) {
        throw new RuntimeException('Firewall nelze bezpečně inicializovat. Worker nebude spuštěný.');
    }
};
foreach (['iptables', 'ip6tables'] as $tool) {
    foreach (['OUTPUT', 'INPUT', 'FORWARD'] as $chain) {
        $run([$tool, '-w', '-P', $chain, 'DROP']);
    }
    $run([$tool, '-w', '-F']);
    $run([$tool, '-w', '-A', 'INPUT', '-m', 'conntrack', '--ctstate', 'ESTABLISHED,RELATED', '-j', 'ACCEPT']);
    // Pouze lokální objevování sousedů nutné pro IPv6, nikoli obecný ICMP tunel.
    if ($tool === 'ip6tables') {
        foreach (['INPUT', 'OUTPUT'] as $chain) {
            foreach (['135', '136'] as $type) {
                $run([$tool, '-w', '-A', $chain, '-p', 'ipv6-icmp', '--icmpv6-type', $type, '-m', 'hl', '--hl-eq', '255', '-j', 'ACCEPT']);
            }
        }
    }
    foreach ($tool === 'iptables' ? PublicIpPolicy::IPV4_DENY : PublicIpPolicy::IPV6_DENY as $cidr) {
        $run([$tool, '-w', '-A', 'OUTPUT', '-d', $cidr, '-j', 'REJECT']);
    }
    if ($tool === 'ip6tables') {
        $run([$tool, '-w', '-A', 'OUTPUT', '!', '-d', '2000::/3', '-j', 'REJECT']);
    } else {
        foreach (['udp', 'tcp'] as $protocol) {
            $run([$tool, '-w', '-A', 'OUTPUT', '-p', $protocol, '-d', $dns, '--dport', '53', '-j', 'ACCEPT']);
        }
    }
    $run([$tool, '-w', '-A', 'OUTPUT', '-m', 'conntrack', '--ctstate', 'ESTABLISHED,RELATED', '-j', 'ACCEPT']);
    $run([$tool, '-w', '-A', 'OUTPUT', '-p', 'tcp', '-m', 'multiport', '--dports', '80,443', '-j', 'ACCEPT']);
}
echo "Firewall IPv4/IPv6 nastavený; následuje zahození oprávnění.\n";
