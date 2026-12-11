<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

final class UsdAmount
{
    public static function parse(string $amount): int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,6}))?$/D', $amount, $match)) {
            throw new \InvalidArgumentException('Použijte USD s nejvýše šesti desetinnými místy.');
        }
        return (int) $match[1] * 1000000 + (int) str_pad($match[2] ?? '', 6, '0');
    }

    public static function format(int $micros): string
    {
        return intdiv($micros, 1000000).'.'.str_pad((string) ($micros % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
