<?php

declare(strict_types=1);

namespace App\Modules\Leads;

final class EmailIdentity
{
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function hash(string $email): string
    {
        return hash_hmac('sha256', self::normalize($email), config('app.key'));
    }
}
