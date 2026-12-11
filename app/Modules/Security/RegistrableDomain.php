<?php

declare(strict_types=1);

namespace App\Modules\Security;

use Pdp\Rules;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

final class RegistrableDomain
{
    private ?Rules $rules = null;

    private ?int $downloadedAt = null;

    public function __construct(private readonly ClockInterface $clock = new NativeClock())
    {
    }

    public function resolve(string $host): string
    {
        if ($this->rules === null) {
            $metadata = json_decode(file_get_contents(resource_path('data/psl.json')), true, 8, JSON_THROW_ON_ERROR);
            $body = file_get_contents(resource_path('data/public_suffix_list.dat'));
            $downloadedAt = strtotime($metadata['downloaded_at']);
            if ($downloadedAt === false || $body === false || !hash_equals($metadata['sha256'], hash('sha256', $body))) {
                throw new RuntimeException('PSL snapshot není aktuální nebo neodpovídá kontrolnímu součtu.');
            }
            $this->rules = Rules::fromString($body);
            $this->downloadedAt = $downloadedAt;
        }
        $this->assertFresh();
        $host = (new UrlNormalizer())->normalize('https://'.$host)->host;
        $resolved = $this->rules->resolve($host);
        $domain = $resolved->registrableDomain()->toString();
        if (!$resolved->suffix()->isKnown() || $domain === '') {
            throw new \InvalidArgumentException('Doména není rozpoznaná v PSL.');
        }
        return $domain;
    }

    private function assertFresh(): void
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->downloadedAt > $now || $this->downloadedAt < $now - config('audit_pipeline.psl_max_age_days') * 86400) {
            throw new RuntimeException('PSL snapshot není aktuální nebo neodpovídá kontrolnímu součtu.');
        }
    }
}
