<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Reports\ReportToken;
use PHPUnit\Framework\TestCase;

final class ReportTokenTest extends TestCase
{
    public function test_token_ma_256_bitu_a_uklada_se_hash(): void
    {
        $first = ReportToken::generate();
        $second = ReportToken::generate();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $first);
        self::assertNotSame($first, $second);
        self::assertNotSame($first, ReportToken::hash($first));
        self::assertSame(hash('sha256', $first), ReportToken::hash($first));
    }
}
